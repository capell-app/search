<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRead\KeepsRecordsOutOfLists;
use Capell\Core\Contracts\PublicRead\KnowsWhetherRecordsStayOutOfLists;
use Capell\Core\Models\Page;
use Capell\Core\Support\PublicRead\PublicListingRegistry;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Search\Contracts\Search;
use Capell\Search\Data\SearchFilterData;
use Capell\Search\Data\SearchResultData;
use Capell\Search\Support\PubliclyReadableSearch;
use Capell\Search\Support\PubliclyReadableSearchPaginator;
use Illuminate\Pagination\LengthAwarePaginator;

it('checks its results when a record can stay out of lists, also without an access rule', function (): void {
    $search = new PubliclyReadableSearch(resolve(Search::class), new PublicPageReadEligibilityRegistry);

    expect($search->restrictsReads())->toBeFalse();

    resolve(PublicListingRegistry::class)->register(new class implements KeepsRecordsOutOfLists
    {
        public function pageableType(): string
        {
            return (new Page)->getMorphClass();
        }

        public function keptOutOfLists(array $ids): array
        {
            return [];
        }
    });

    expect($search->restrictsReads())->toBeTrue();
});

it('keeps the total and the page numbers until a record of the site stays out of lists', function (): void {
    $driver = new class implements Search
    {
        /** @return LengthAwarePaginator<int, SearchResultData> */
        public function search(string $query, int $perPage = 10, int $page = 1, ?int $siteId = null, ?int $languageId = null, ?SearchFilterData $filters = null): LengthAwarePaginator
        {
            $results = array_map(static fn (int $number): SearchResultData => new SearchResultData(title: 'Page ' . $number, url: 'http://localhost/page-' . $number, excerpt: '', type: 'page'), range(1, 25));

            return new LengthAwarePaginator(array_slice($results, ($page - 1) * $perPage, $perPage), 25, $perPage, $page);
        }

        public function highlight(string $text, string $query): string
        {
            return e($text);
        }
    };
    $records = new class implements KeepsRecordsOutOfLists, KnowsWhetherRecordsStayOutOfLists
    {
        public ?int $site = null;

        public function pageableType(): string
        {
            return (new Page)->getMorphClass();
        }

        public function keptOutOfLists(array $ids): array
        {
            return [];
        }

        public function anyStayOutOfLists(?int $siteId = null): bool
        {
            return $this->site !== null && ($siteId === null || $siteId === $this->site);
        }
    };
    resolve(PublicListingRegistry::class)->register($records);
    $search = static function (int $siteId) use ($driver): LengthAwarePaginator {
        app()->forgetScopedInstances();
        $results = (new PubliclyReadableSearch($driver, new PublicPageReadEligibilityRegistry))->search('page', siteId: $siteId);
        throw_unless($results instanceof LengthAwarePaginator, LogicException::class, 'Expected pages of results.');

        return $results;
    };

    expect([$search(1)->total(), $search(1)->lastPage()])->toBe([25, 3])
        ->and($search(1))->not->toBeInstanceOf(PubliclyReadableSearchPaginator::class);

    $records->site = 1;

    expect($search(1))->toBeInstanceOf(PubliclyReadableSearchPaginator::class)
        ->and($search(2)->total())->toBe(25);
});
