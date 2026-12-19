<?php

declare(strict_types=1);

use Capell\Search\Actions\RecordSearchAction;
use Capell\Search\Data\SearchRequestData;
use Capell\Search\Data\SearchVisitorIdentityData;
use Capell\Search\Models\SearchLog;

beforeEach(function (): void {
    config()->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
    config()->set('capell-search.logs.table_name', 'search_logs');
    config()->set('capell-search.minimum_query_length', 2);
    config()->set('capell-search.record_search_logs', true);
});

// The migrated table is used as it ships: a hand-built fixture would hide a column too narrow for the ciphertext.
test('records a query at the length limit, because its ciphertext is stored in the migrated column', function (): void {
    $query = str_repeat('a', 255);

    $log = RecordSearchAction::run(new SearchRequestData(query: $query), 3, new SearchVisitorIdentityData('ip-hash', 'user-agent-hash'));

    expect($log)->toBeInstanceOf(SearchLog::class)
        ->and(SearchLog::query()->sole()->query)->toBe($query);
});
