<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\PublishPackageMigrationsAction;
use Capell\Core\Actions\Install\RunMigrationsAction;
use Capell\Core\Facades\CapellCore;
use Capell\Search\Actions\InstallSearchPackageAction;
use Capell\Search\Actions\PublishSearchAssetsAction;
use Capell\Search\Actions\RecordSearchAction;
use Capell\Search\Data\SearchRequestData;
use Capell\Search\Models\SearchLog;
use Capell\Search\Support\Hashing\SearchLogHashSecret;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    config()->set('capell-search.record_search_logs', true);
    config()->set('capell-search.logs.hash_secret');

    foreach ([PublishPackageMigrationsAction::class, RunMigrationsAction::class, PublishSearchAssetsAction::class] as $step) {
        app()->bind($step, static fn (): object => new class
        {
            public function handle(mixed ...$arguments): void {}
        });
    }

    $this->environmentFolder = sys_get_temp_dir() . '/capell-search-install-' . bin2hex(random_bytes(6));
    File::makeDirectory($this->environmentFolder);
    app()->useEnvironmentPath($this->environmentFolder);
    app()->loadEnvironmentFrom('.env');
});

afterEach(function (): void {
    File::deleteDirectory($this->environmentFolder);
});

function installSearchForSecretTest(): void
{
    InstallSearchPackageAction::run(CapellCore::getPackage('capell-app/search'));
}

it('records searches on a site that has just installed the package', function (): void {
    File::put($this->environmentFolder . '/.env', "APP_NAME=Shop\n");

    installSearchForSecretTest();
    $secret = config()->string('capell-search.logs.hash_secret');

    expect(RecordSearchAction::run(new SearchRequestData(query: 'gift shop'), 3))->toBeInstanceOf(SearchLog::class)
        ->and(File::get($this->environmentFolder . '/.env'))->toContain('APP_NAME=Shop')
        ->and(File::get($this->environmentFolder . '/.env'))->toContain(SearchLogHashSecret::ENVIRONMENT_KEY . '=' . $secret);
});

it('keeps the secret a site already has when the package is installed again', function (): void {
    $before = SearchLogHashSecret::ENVIRONMENT_KEY . "=the-secret-of-this-site\n";
    File::put($this->environmentFolder . '/.env', $before);

    installSearchForSecretTest();

    expect(File::get($this->environmentFolder . '/.env'))->toBe($before)
        ->and(config('capell-search.logs.hash_secret'))->toBe('the-secret-of-this-site');
});

it('finishes the installation on a site without an environment file, and reports no fault', function (): void {
    Exceptions::fake();

    installSearchForSecretTest();

    expect(SearchLogHashSecret::configured())->toBeFalse();
    Exceptions::assertNothingReported();
});

it('finishes the installation when the environment file cannot be written', function (): void {
    Exceptions::fake();
    File::put($this->environmentFolder . '/.env', "APP_NAME=Shop\n");
    chmod($this->environmentFolder . '/.env', 0444);

    installSearchForSecretTest();

    expect(SearchLogHashSecret::configured())->toBeFalse();
    Exceptions::assertReported(RuntimeException::class);
})->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'Root may write to every file.');
