<?php

declare(strict_types=1);

use Capell\Tests\Support\RequestedServerDatabase;
use Capell\Tests\Support\TimestampColumnScenario;

function runSearchTimestampToDateTimeMigration(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_12_000001_convert_search_timestamp_columns_to_datetime.php';
    $migration->up();
}

afterEach(function (): void {
    RequestedServerDatabase::restore(static fn () => TimestampColumnScenario::drop('search_logs'));
});

it('converts the TIMESTAMP column an existing install holds to DATETIME, keeping its value and index, once', function (): void {
    RequestedServerDatabase::use();
    $table = TimestampColumnScenario::create('search_logs', 'searched_at', 'timestamp');

    runSearchTimestampToDateTimeMigration();
    $converted = TimestampColumnScenario::column($table, 'searched_at');
    $again = TimestampColumnScenario::alterStatements(runSearchTimestampToDateTimeMigration(...));

    expect($converted['type'])->toBe('datetime')
        ->and($converted['indexed'])->toBeTrue()
        ->and($converted['value'])->toBe(TimestampColumnScenario::VALUE)
        ->and($again)->toBe([]);
});

it('changes nothing on a fresh install, where the column is already DATETIME', function (): void {
    RequestedServerDatabase::use();
    $table = TimestampColumnScenario::create('search_logs', 'searched_at', 'datetime');

    $statements = TimestampColumnScenario::alterStatements(runSearchTimestampToDateTimeMigration(...));

    expect($statements)->toBe([])
        ->and(TimestampColumnScenario::column($table, 'searched_at'))->toBe(['type' => 'datetime', 'indexed' => true, 'value' => TimestampColumnScenario::VALUE]);
});
