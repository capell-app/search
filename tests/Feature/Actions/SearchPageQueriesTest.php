<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Search\Actions\BuildSearchPageViewDataAction;
use Capell\Search\Contracts\Search;
use Capell\Search\Data\SearchFilterData;
use Capell\Search\Data\SearchResultData;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;

test('a page of ten results asks the database no more often than a page of one', function (): void {
    $site = Site::factory()->createOne();
    $questions = static function (int $results) use ($site): int {
        app()->instance(Search::class, new class($results) implements Search
        {
            public function __construct(private int $results) {}

            public function search(string $query, int $perPage = 10, int $page = 1, ?int $siteId = null, ?int $languageId = null, ?SearchFilterData $filters = null): LengthAwarePaginator
            {
                return new Paginator(array_map(
                    static fn (int $number): SearchResultData => new SearchResultData(title: 'Mug ' . $number, url: '/mugs/' . $number, excerpt: ''),
                    range(1, $this->results),
                ), $this->results, $perPage, $page);
            }

            public function highlight(string $text, string $query): string
            {
                return $text;
            }
        });
        $request = Request::create('/search', 'GET', ['q' => 'mug']);
        $request->attributes->set('site', $site);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = BuildSearchPageViewDataAction::run($request);

        expect($page->clickTrackingTokens)->toHaveCount($results)->each->toBeString();

        return count(DB::getQueryLog());
    };

    $questions(1);

    expect($questions(10))->toBe($questions(1));
});
