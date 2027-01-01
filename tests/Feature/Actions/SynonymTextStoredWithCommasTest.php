<?php

declare(strict_types=1);

use Capell\Search\Actions\ResolveExpandedSearchQueriesAction;

test('each word of a synonym stored as one text with commas is searched for', function (): void {
    config()->set('capell-search.synonyms', ['tee' => 't-shirt, polo shirt']);

    expect(ResolveExpandedSearchQueriesAction::run('red tee'))->toBe(['red tee', 'red t-shirt', 'red polo shirt'])
        ->and(ResolveExpandedSearchQueriesAction::run('polo shirt'))->toContain('tee');
});
