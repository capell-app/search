<?php

declare(strict_types=1);

use Capell\Search\Actions\ApplySearchResultEnhancementsAction;
use Capell\Search\Data\SearchResultData;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

test('of two equal results the one changed lately comes first', function (): void {
    $results = new LengthAwarePaginator(new Collection([
        new SearchResultData(title: 'Old price list', url: '/prices-old', excerpt: '', score: 5.0, updatedAt: now()->subYears(5)),
        new SearchResultData(title: 'New price list', url: '/prices-new', excerpt: '', score: 5.0, updatedAt: now()->subDay()),
    ]), 2, 10, 1);

    $urls = new Collection(ApplySearchResultEnhancementsAction::run($results, 'price list')->items())->pluck('url')->all();

    expect($urls)->toBe(['/prices-new', '/prices-old']);
});
