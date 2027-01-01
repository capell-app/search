<?php

declare(strict_types=1);

use Capell\Core\Data\UpgradeContext;
use Capell\Search\Actions\HashSearchRetentionValueAction;
use Capell\Search\Actions\RecordSearchAction;
use Capell\Search\Data\SearchRequestData;
use Capell\Search\Models\SearchLog;
use Capell\Search\Support\Hashing\SearchLogHashSecret;
use Capell\Search\Upgrade\CreateSearchLogSecretUpgradeTask;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    config()->set('capell-search.record_search_logs', true);
    config()->set('capell-search.logs.hash_secret');

    $this->environmentFolder = sys_get_temp_dir() . '/capell-search-upgrade-' . bin2hex(random_bytes(6));
    File::makeDirectory($this->environmentFolder);
    app()->useEnvironmentPath($this->environmentFolder);
    app()->loadEnvironmentFrom('.env');
});

afterEach(function (): void {
    File::deleteDirectory($this->environmentFolder);
});

/** Runs what Core's upgrade runs for Search, and gives back what the person at the console reads. */
function upgradeSearchForSecretTest(bool $dryRun = false): string
{
    $context = new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: [], dryRun: $dryRun);

    foreach (app()->tagged('capell.upgrade-tasks') as $task) {
        if ($task instanceof CreateSearchLogSecretUpgradeTask) {
            expect($task->run($context))->toBeTrue();
        }
    }

    return implode("\n", $context->takeNotes());
}

it('records searches after an upgrade of a site that had no secret', function (): void {
    File::put($this->environmentFolder . '/.env', "APP_NAME=Shop\n");

    expect(RecordSearchAction::run(new SearchRequestData(query: 'gift shop'), 3))->toBeNull();

    $notes = upgradeSearchForSecretTest();
    $secret = config()->string('capell-search.logs.hash_secret');

    expect(RecordSearchAction::run(new SearchRequestData(query: 'gift shop'), 3))->toBeInstanceOf(SearchLog::class)
        ->and(File::get($this->environmentFolder . '/.env'))->toContain('APP_NAME=Shop', SearchLogHashSecret::ENVIRONMENT_KEY . '=' . $secret)
        ->and($notes)->not->toBe('')
        ->and($notes)->not->toContain($secret);
});

it('counts searches from before the secret together with new ones', function (): void {
    File::put($this->environmentFolder . '/.env', '');
    $oldHash = hash_hmac('sha256', 'gift shop', 'an earlier key');
    DB::table((new SearchLog)->getTable())->insert([
        'query' => Crypt::encryptString('gift shop'),
        'normalized_query' => $oldHash,
        'normalized_query_hash' => $oldHash,
        'results_count' => 2,
        'searched_at' => now(),
    ]);

    upgradeSearchForSecretTest();

    expect(DB::table((new SearchLog)->getTable())->sole()->normalized_query)->toBe(HashSearchRetentionValueAction::run('gift shop'));
});

it('finishes the upgrade and says what to do when the environment file cannot be written', function (): void {
    expect(upgradeSearchForSecretTest())->toContain(SearchLogHashSecret::ENVIRONMENT_KEY)
        ->and(SearchLogHashSecret::configured())->toBeFalse();
});

it('leaves the environment file alone when the site has a secret, and in a rehearsal', function (?string $secret, bool $dryRun): void {
    config()->set('capell-search.logs.hash_secret', $secret);
    File::put($this->environmentFolder . '/.env', "APP_NAME=Shop\n");

    upgradeSearchForSecretTest($dryRun);

    expect(File::get($this->environmentFolder . '/.env'))->toBe("APP_NAME=Shop\n")
        ->and(config('capell-search.logs.hash_secret'))->toBe($secret);
})->with([
    'has a secret' => ['the-secret-of-this-site', false],
    'rehearsal' => [null, true],
]);
