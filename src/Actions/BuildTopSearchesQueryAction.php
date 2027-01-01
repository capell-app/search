<?php

declare(strict_types=1);

namespace Capell\Search\Actions;

use Capell\Search\Data\SearchInsightsWindowData;
use Capell\Search\Data\SearchTermSummaryData;
use Capell\Search\Models\SearchLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildTopSearchesQueryAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Collection<int, SearchTermSummaryData>
     */
    public function handle(SearchInsightsWindowData $window, ?int $limit = 10): Collection
    {
        if ($limit !== null && $limit <= 0) {
            return collect();
        }

        $terms = SearchLog::query()
            ->select([
                'normalized_query',
                DB::raw('MIN(query) as query'),
                DB::raw('COUNT(*) as searches'),
                DB::raw('MAX(id) as latest_id'),
            ])
            ->whereBetween('searched_at', [$window->start, $window->end])
            ->when($window->siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $window->siteId))
            ->groupBy('normalized_query')
            ->orderByDesc('searches')
            ->orderBy('latest_id');

        if ($limit !== null) {
            $terms->limit($limit);
        }

        // The number of results a visitor gets now: that of the latest search for the term, not all of them added up.
        return SearchLog::query()
            ->fromSub($terms, 'terms')
            ->join((new SearchLog)->getTable() . ' as latest', 'latest.id', '=', 'terms.latest_id')
            ->select(['terms.query', 'terms.normalized_query', 'terms.searches', 'latest.results_count'])
            ->orderByDesc('terms.searches')
            ->orderBy('terms.latest_id')
            ->get()
            ->map(fn (SearchLog $log): SearchTermSummaryData => new SearchTermSummaryData(
                query: $log->query,
                normalizedQuery: $log->normalized_query,
                searches: (int) $log->searches,
                resultsCount: (int) $log->results_count,
            ))
            ->values();
    }
}
