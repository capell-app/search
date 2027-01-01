<?php

declare(strict_types=1);

namespace Capell\Search\Actions;

use Capell\Search\Contracts\Search;
use Capell\Search\Data\SearchableSourceData;
use Capell\Search\Data\SearchFacetGroupData;
use Capell\Search\Data\SearchFacetOptionData;
use Capell\Search\Data\SearchFilterData;
use Capell\Search\Data\SearchRequestData;
use Capell\Search\Support\PubliclyReadableSearchPaginator;
use Capell\Search\Support\SearchableSourceRegistry;
use Capell\Search\Support\SearchAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static list<SearchFacetGroupData> run(Request $request, string $query, SearchFilterData $filters, ?int $siteId = null, ?int $languageId = null)
 */
final readonly class BuildSearchFacetGroupsAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private Search $search,
        private SearchableSourceRegistry $registry,
    ) {}

    /**
     * @return list<SearchFacetGroupData>
     */
    public function handle(
        Request $request,
        string $query,
        SearchFilterData $filters,
        ?int $siteId = null,
        ?int $languageId = null,
    ): array {
        $normalizedQuery = NormalizeSearchQueryAction::run($query);
        $minimumLength = $this->integerSetting('minimum_query_length', 'capell-search.minimum_query_length', 2);

        if (
            ! (bool) config('capell-search.filters.enabled', true)
            || ! (bool) config('capell-search.filters.facet_groups', true)
            || $normalizedQuery === ''
            || mb_strlen($normalizedQuery) < $minimumLength
        ) {
            return [];
        }

        $sources = $this->registry->enabled();

        return array_values(array_filter([
            $this->typeGroup($request, $normalizedQuery, $filters, $sources, $siteId, $languageId),
            $this->sourceGroup($request, $normalizedQuery, $filters, $sources, $siteId, $languageId),
        ], static fn (?SearchFacetGroupData $group): bool => $group instanceof SearchFacetGroupData && $group->hasOptions()));
    }

    /**
     * @param  Collection<string, SearchableSourceData>  $sources
     */
    private function typeGroup(
        Request $request,
        string $query,
        SearchFilterData $filters,
        Collection $sources,
        ?int $siteId,
        ?int $languageId,
    ): SearchFacetGroupData {
        $types = $sources
            ->mapToGroups(static fn (SearchableSourceData $source): array => [$source->type => $source])
            ->map(static fn (Collection $group, string $type): string => ResolveSearchResultTypeLabelAction::run($type))
            ->sort()
            ->all();

        $options = [];

        foreach ($types as $type => $label) {
            $selected = in_array($type, $filters->types, true);
            $count = $this->count($query, new SearchFilterData(
                types: [$type],
                sourceKeys: $filters->sourceKeys,
            ), $siteId, $languageId);

            if ($count === 0 && ! $selected) {
                continue;
            }

            $options[] = new SearchFacetOptionData(
                key: $type,
                label: $label,
                count: $count,
                selected: $selected,
                url: $this->url($request, 'type', $type, $selected),
            );
        }

        return new SearchFacetGroupData(
            key: 'type',
            label: __('capell-search::generic.filter_by_type'),
            options: $options,
        );
    }

    private function integerSetting(string $settingKey, string $configKey, int $fallback): int
    {
        $value = ResolveSearchSettingAction::run($settingKey, $configKey, $fallback);

        return is_numeric($value) ? (int) $value : $fallback;
    }

    /**
     * @param  Collection<string, SearchableSourceData>  $sources
     */
    private function sourceGroup(
        Request $request,
        string $query,
        SearchFilterData $filters,
        Collection $sources,
        ?int $siteId,
        ?int $languageId,
    ): SearchFacetGroupData {
        $options = [];

        foreach ($sources->sortBy('label') as $source) {
            $selected = in_array($source->key, $filters->sourceKeys, true);
            $count = $this->count($query, new SearchFilterData(
                types: $filters->types,
                sourceKeys: [$source->key],
            ), $siteId, $languageId);

            if ($count === 0 && ! $selected) {
                continue;
            }

            $options[] = new SearchFacetOptionData(
                key: $source->key,
                label: $source->label,
                count: $count,
                selected: $selected,
                url: $this->url($request, 'source', $source->key, $selected),
            );
        }

        return new SearchFacetGroupData(
            key: 'source',
            label: __('capell-search::generic.filter_by_source'),
            options: $options,
        );
    }

    /**
     * The number of matches for a facet, or null when it is withheld: while
     * public reads are restricted, only readable matches may be counted and
     * the full count is never computed.
     */
    private function count(string $query, SearchFilterData $filters, ?int $siteId, ?int $languageId): ?int
    {
        // With synonyms or corrections in play the results page searches several expanded queries,
        // so count through the same path; otherwise one direct query is enough.
        $results = count(ResolveExpandedSearchQueriesAction::run($query, $siteId)) > 1
            ? RunSearchAction::run(new SearchRequestData(
                query: $query,
                page: 1,
                perPage: 1,
                siteId: $siteId,
                languageId: $languageId,
                filters: $filters,
            ))
            : $this->search->search(
                query: $query,
                perPage: 1,
                page: 1,
                siteId: $siteId,
                languageId: $languageId,
                filters: $filters,
            );

        if (! PubliclyReadableSearchPaginator::hasExactTotal($results)) {
            // An empty bounded page that can continue has not found nothing:
            // its count is unknown, so the facet stays.
            return $results->items() === [] && ! $results->hasMorePages() ? 0 : null;
        }

        return $results->total();
    }

    private function url(Request $request, string $key, string $value, bool $selected): string
    {
        $parameters = $request->query();
        // A filter starts a new read: a cursor belongs to the read it came from.
        unset($parameters['page'], $parameters[PubliclyReadableSearchPaginator::CURSOR_NAME]);

        $values = data_get($parameters, $key, []);
        $values = is_array($values) ? $values : [$values];
        $values = array_values(array_filter(
            array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $values),
            static fn (string $item): bool => $item !== '',
        ));

        $parameters[$key] = $selected
            ? array_values(array_diff($values, [$value]))
            : array_values(array_unique([...$values, $value]));

        if ($parameters[$key] === []) {
            unset($parameters[$key]);
        }

        return SearchAddress::results($parameters, absolute: true);
    }
}
