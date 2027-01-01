<?php

declare(strict_types=1);

namespace Capell\Search\Actions;

use Capell\Search\Contracts\Search;
use Capell\Search\Data\AutocompleteQuerySuggestionData;
use Capell\Search\Data\AutocompleteSearchResponseData;
use Capell\Search\Data\AutocompleteSearchResultData;
use Capell\Search\Data\SearchFilterData;
use Capell\Search\Data\SearchQueryMetadataData;
use Capell\Search\Data\SearchResultData;
use Capell\Search\Support\SearchAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static AutocompleteSearchResponseData run(Request $request)
 */
final readonly class RunAutocompleteSearchAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private Search $search,
    ) {}

    public function handle(Request $request): AutocompleteSearchResponseData
    {
        $typed = $request->query('q');
        $query = is_string($typed) ? $typed : '';
        $normalizedQuery = NormalizeSearchQueryAction::run($query);
        $minimumLength = $this->integerSetting(
            'minimum_query_length',
            'capell-search.minimum_query_length',
            2,
        );
        $filters = NormalizeSearchFiltersAction::run($request);
        $correctedQuery = ResolveCorrectedSearchQueryAction::run((string) $normalizedQuery);
        $metadata = new SearchQueryMetadataData(
            original: $query,
            normalized: (string) $normalizedQuery,
            corrected: $correctedQuery,
            expanded: $normalizedQuery === '' ? [] : ResolveExpandedSearchQueriesAction::run((string) $normalizedQuery, $this->integerOrNull(data_get($request->attributes->get('site'), 'id'))),
            filters: $filters,
        );

        if ($normalizedQuery === '' || mb_strlen((string) $normalizedQuery) < $minimumLength) {
            return $this->emptyResponse($query, $minimumLength, $filters, $metadata);
        }

        $limit = max(1, min(20, $this->integerConfig('capell-search.autocomplete.limit', 6)));
        $site = $request->attributes->get('site');
        $language = $request->attributes->get('language');
        $siteId = is_object($site) ? $this->integerOrNull(data_get($site, 'id')) : null;
        $languageId = is_object($language) ? $this->integerOrNull(data_get($language, 'id')) : null;

        if ($siteId === null) {
            // Site resolution failed for this request: refuse to search rather
            // than falling through to an unscoped, cross-site autocomplete query.
            return $this->emptyResponse($query, $minimumLength, $filters, $metadata);
        }

        return new AutocompleteSearchResponseData(
            query: $query,
            minimumLength: $minimumLength,
            results: array_values($this->matches($metadata->expanded, $limit, $siteId, $languageId, $filters)
                ->map(static fn (SearchResultData $result): AutocompleteSearchResultData => new AutocompleteSearchResultData(
                    title: $result->title,
                    url: $result->url,
                    excerpt: $result->excerpt,
                    type: $result->type,
                    typeLabel: $result->typeLabel ?? ResolveSearchResultTypeLabelAction::run($result->type),
                    score: $result->score,
                ))
                ->all()),
            querySuggestions: $this->querySuggestions(
                query: (string) $normalizedQuery,
                correctedQuery: $correctedQuery,
                limit: $limit,
                siteId: $siteId,
                languageId: $languageId,
            ),
            allResultsUrl: $this->allResultsUrl($query, $filters),
            metadata: $metadata,
        );
    }

    /**
     * What the visitor typed comes first. Its synonyms and corrections fill the places that are left, so a word
     * that finds a page on the results page finds it here too.
     *
     * @param  list<string>  $queries
     * @return Collection<int, SearchResultData>
     */
    private function matches(array $queries, int $limit, int $siteId, ?int $languageId, SearchFilterData $filters): Collection
    {
        $queries = array_slice($queries, 0, max(1, min(10, $this->integerConfig('capell-search.query_expansion.max_queries', 3))));
        /** @var Collection<int, SearchResultData> $matches */
        $matches = new Collection;

        foreach ($queries as $query) {
            $results = $this->search->search(
                query: $query,
                perPage: $limit,
                page: 1,
                siteId: $siteId,
                languageId: $languageId,
                filters: $filters,
            );

            foreach ($results->items() as $result) {
                $safeResult = SanitizeSearchResultAction::run($result);

                if ($safeResult instanceof SearchResultData) {
                    $matches->push($safeResult);
                }
            }

            $matches = $matches->unique(static fn (SearchResultData $result): string => $result->url)->values();

            if ($matches->count() >= $limit) {
                break;
            }
        }

        return $matches->take($limit)->values();
    }

    private function emptyResponse(
        string $query,
        int $minimumLength,
        SearchFilterData $filters,
        SearchQueryMetadataData $metadata,
    ): AutocompleteSearchResponseData {
        return new AutocompleteSearchResponseData(
            query: $query,
            minimumLength: $minimumLength,
            results: [],
            querySuggestions: [],
            allResultsUrl: $this->allResultsUrl($query, $filters),
            metadata: $metadata,
        );
    }

    private function allResultsUrl(string $query, SearchFilterData $filters): string
    {
        $parameters = ['q' => $query];

        if ($filters->types !== []) {
            $parameters['type'] = $filters->types;
        }

        if ($filters->sourceKeys !== []) {
            $parameters['source'] = $filters->sourceKeys;
        }

        return SearchAddress::results($parameters);
    }

    /**
     * @return list<AutocompleteQuerySuggestionData>
     */
    private function querySuggestions(
        string $query,
        ?string $correctedQuery,
        int $limit,
        ?int $siteId,
        ?int $languageId,
    ): array {
        $suggestions = BuildAutocompleteQuerySuggestionsAction::run(
            query: $query,
            limit: $limit,
            siteId: $siteId,
            languageId: $languageId,
        );

        if ($correctedQuery === null || $correctedQuery === $query) {
            return $suggestions;
        }

        return array_values(array_filter(
            $suggestions,
            static fn (AutocompleteQuerySuggestionData $suggestion): bool => $suggestion->query !== $correctedQuery,
        ));
    }

    private function integerSetting(string $settingKey, string $configKey, int $fallback): int
    {
        $value = ResolveSearchSettingAction::run($settingKey, $configKey, $fallback);

        return is_numeric($value) ? (int) $value : $fallback;
    }

    private function integerConfig(string $key, int $fallback): int
    {
        $value = config($key, $fallback);

        return is_numeric($value) ? (int) $value : $fallback;
    }

    private function integerOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
