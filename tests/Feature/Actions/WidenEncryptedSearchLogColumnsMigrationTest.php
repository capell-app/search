<?php

declare(strict_types=1);

use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(UsesIsolatedMigrationDatabase::class);

function searchLogColumnType(string $column): string
{
    $found = collect(Schema::getColumns('search_logs'))->firstWhere('name', $column);

    return is_array($found) && is_string($found['type_name'] ?? null) ? $found['type_name'] : '';
}

test('widening the encrypted search log columns keeps every stored value byte for byte', function (): void {
    config()->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
    Schema::table('search_logs', static function (Blueprint $table): void {
        $table->string('query', 255)->change();
        $table->string('clicked_result_url', 255)->nullable()->change();
    });
    $query = Crypt::encryptString('existing query');
    $url = Crypt::encryptString('/existing-result');
    $id = DB::table('search_logs')->insertGetId([
        'query' => $query,
        'normalized_query' => 'hash',
        'clicked_result_url' => $url,
        'results_count' => 4,
        'searched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $withoutUrl = DB::table('search_logs')->insertGetId([
        'query' => $query,
        'normalized_query' => 'hash-two',
        'results_count' => 0,
        'searched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_13_000001_widen_encrypted_search_log_columns.php';
    $migration->up();
    $migration->up();

    expect(searchLogColumnType('query'))->toBe('text')
        ->and(searchLogColumnType('clicked_result_url'))->toBe('text')
        ->and(DB::table('search_logs')->where('id', $id)->value('query'))->toBe($query)
        ->and(DB::table('search_logs')->where('id', $id)->value('clicked_result_url'))->toBe($url)
        ->and(DB::table('search_logs')->where('id', $id)->value('results_count'))->toBe(4)
        ->and(DB::table('search_logs')->where('id', $withoutUrl)->value('clicked_result_url'))->toBeNull();
});
