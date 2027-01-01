<?php

declare(strict_types=1);

namespace Capell\Search\Actions;

use Capell\Search\Contracts\Search;
use Capell\Search\Data\SearchFilterData;
use Capell\Search\Data\SearchPageViewData;
use Capell\Search\Data\SearchRequestData;
use Capell\Search\Data\SearchResultData;
use Capell\Search\Support\PubliclyReadableSearchPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static SearchPageViewData run(Request $request)
 */
final readonly class BuildSearchPageViewDataAction
{
    use AsFake;
    use AsObject;

    public function __construct(private Search $search) {}

    public function handle(Request $request): SearchPageViewData
    {
        $typed = $request->query('q');
        // An address with q[]=... holds a list, which is no words to search for.
        $query = is_string($typed) ? $typed : '';
        $data = $this->searchRequestData(
            query: $query,
            page: min(max(1, (int) $request->query('page', 1)), max(1, Config::integer('capell-search.max_page', 100))),
            perPage: $this->resultsPerPage(),
            request: $request,
        );

        if ($data->siteId === null) {
            return $this->emptySearchPageViewData($query, $data, $request);
        }

        $results = RunSearchAction::run($data)->withPath($request->url())->appends($request->query());
        $facetGroups = BuildSearchFacetGroupsAction::run(
            request: $request,
            query: $query,
            filters: $data->filters ?? new SearchFilterData,
            siteId: $data->siteId,
            languageId: $data->languageId,
        );

        if (CanCollectSearchAnalyticsAction::run($request)) {
            RecordSearchAction::dispatchAfterResponse($data, $results->total());
        }

        // Read once for the page: each read of a setting asks the database.
        $minimumLength = ResolveSearchSettingAction::run('minimum_query_length', 'capell-search.minimum_query_length', 2);
        $minimumLength = is_numeric($minimumLength) ? (int) $minimumLength : 2;

        return new SearchPageViewData(
            query: $query,
            results: $results,
            highlightedResults: $this->highlightedResults($results, $query),
            facetGroups: $facetGroups,
            clickTrackingTokens: collect($results->items())
                ->mapWithKeys(static fn (SearchResultData $result): array => [
                    $result->url => GenerateSearchClickTokenAction::run($data, $result->url, $minimumLength),
                ])
                ->all(),
        );
    }

    /**
     * Site resolution failed for this request (no `site` route/request attribute
     * could be resolved to an id). Refuse to search rather than falling through
     * to an unscoped, cross-site query: return a safe empty result set instead.
     */
    private function emptySearchPageViewData(string $query, SearchRequestData $data, Request $request): SearchPageViewData
    {
        /** @var list<SearchResultData> $items */
        $items = [];

        $results = new Paginator($items, 0, $data->perPage, $data->page)->withPath($request->url());

        return new SearchPageViewData(
            query: $query,
            results: $results,
            highlightedResults: new Collection,
            facetGroups: [],
            clickTrackingTokens: [],
        );
    }

    private function resultsPerPage(): int
    {
        $value = ResolveSearchSettingAction::run(
            'results_per_page',
            'capell-search.results_per_page',
            10,
        );

        return is_int($value) ? $value : 10;
    }

    private function searchRequestData(string $query, int $page, int $perPage, Request $request): SearchRequestData
    {
        $site = $request->attributes->get('site');
        $language = $request->attributes->get('language');

        return new SearchRequestData(
            query: $query,
            page: $page,
            perPage: $perPage,
            siteId: $this->modelId($site),
            languageId: $this->modelId($language),
            filters: NormalizeSearchFiltersAction::run($request),
            cursor: is_string($request->query(PubliclyReadableSearchPaginator::CURSOR_NAME)) ? $request->query(PubliclyReadableSearchPaginator::CURSOR_NAME) : null,
            reference: (string) Str::ulid(),
        );
    }

    private function modelId(mixed $model): ?int
    {
        $identifier = is_object($model) ? data_get($model, 'id') : null;

        return is_int($identifier) ? $identifier : null;
    }

    /**
     * @param  LengthAwarePaginator<int, SearchResultData>  $results
     * @return Collection<int, array{title: string, excerpt: string}>
     */
    private function highlightedResults(LengthAwarePaginator $results, string $query): Collection
    {
        return collect($results->items())
            ->map(fn (SearchResultData $result): array => [
                'title' => $this->search->highlight($result->title, $query),
                'excerpt' => $this->search->highlight($result->excerpt, $query),
            ])
            ->values();
    }
}
