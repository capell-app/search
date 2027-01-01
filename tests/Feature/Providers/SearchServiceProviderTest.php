<?php

declare(strict_types=1);

use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\DiscoveryFoundation\Contracts\PublicUrlContributor;
use Capell\Search\Contracts\Search;
use Capell\Search\Data\SearchResultData;
use Capell\Search\Drivers\DatabaseSearch;
use Capell\Search\Drivers\ScoutSearch;
use Capell\Search\Drivers\SiteDiscoverySearch;
use Capell\Search\Enums\SearchDriver;
use Capell\Search\Filament\Settings\SearchSettingsSchema;
use Capell\Search\Models\SearchLog;
use Capell\Search\Providers\SearchServiceProvider;
use Capell\Search\Settings\SearchSettings;
use Capell\Search\Support\PubliclyReadableSearch;
use Capell\Search\Support\SearchableSourceRegistry;
use Capell\Search\Tests\Fixtures\ProviderSearchUrlContributor;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\Translator;
use Symfony\Component\Process\Process;

uses(UsesIsolatedMigrationDatabase::class);

function searchProviderSources(): void
{
    Schema::create('provider_search_entries', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('slug');
        $table->string('status');
        $table->text('excerpt');
        $table->text('body');
    });
    DB::table('provider_search_entries')->insert([
        'title' => 'Provider marker database',
        'slug' => 'database-marker',
        'status' => 'published',
        'excerpt' => '',
        'body' => '',
    ]);
    config()->set('capell-search.database.table', 'provider_search_entries');
    $language = Language::factory()->english()->create(['status' => true]);
    $site = Site::factory()->withTranslations($language)->create(['status' => true]);
    app()->instance(ProviderSearchUrlContributor::class, new ProviderSearchUrlContributor($site, $language));
    app()->tag(ProviderSearchUrlContributor::class, PublicUrlContributor::TAG);
}

/** @return list<string> */
function searchProviderResultTitles(): array
{
    return array_values(array_map(
        static fn (SearchResultData $result): string => $result->title,
        resolve(Search::class)->search('Provider marker')->items(),
    ));
}

test('provider uses the default, configured and settings search drivers in order of precedence', function (): void {
    searchProviderSources();
    app()->register(SearchServiceProvider::class);

    expect(searchProviderResultTitles())->toBe(['Provider marker registry']);

    config()->set('capell-search.driver', SearchDriver::Database->value);
    expect(searchProviderResultTitles())->toBe(['Provider marker database']);

    config()->set('capell-search.driver', SearchDriver::SiteDiscovery->value);
    expect(searchProviderResultTitles())->toBe(['Provider marker registry']);

    $settings = new SearchSettings;
    $settings->driver = SearchDriver::Database;

    app()->instance(SearchSettings::class, $settings);
    config()->set('capell-search.driver', SearchDriver::Scout->value);

    expect(searchProviderResultTitles())->toBe(['Provider marker database']);
});

test('site search settings expose defaults', function (): void {
    expect(new SearchSettings)
        ->enabled->toBeTrue()
        ->show_header_search->toBeTrue()
        ->results_per_page->toBe(10)
        ->driver->toBe(SearchDriver::SiteDiscovery)
        ->record_search_logs->toBeTrue()
        ->log_retention_days->toBe(180)
        ->hash_visitor_data->toBeTrue()
        ->minimum_query_length->toBe(2);

    expect(config('capell-search.logs.retention_days'))->toBe((new SearchSettings)->log_retention_days);
});

test('search driver options expose translated filament labels', function (): void {
    __('capell-search::settings.driver');
    resolve(Translator::class)->addLines([
        'settings.driver_options.database' => 'SQL text matching',
        'settings.driver_options.site_discovery' => 'Local page catalogue',
        'settings.driver_options.scout' => 'External engine adapter',
    ], app()->getLocale(), 'capell-search');

    foreach (SearchDriver::cases() as $driver) {
        $key = 'capell-search::settings.driver_options.' . $driver->value;
        expect($driver->getLabel())->toBe(__($key))->not->toBe($key);
    }

    expect(array_column(SearchDriver::cases(), 'value'))->toBe(['database', 'site_discovery', 'scout']);
});

test('provider registers search settings metadata, schema and management surface', function (): void {
    $registry = resolve(SettingsSchemaRegistry::class);

    expect($registry->getSettingsClass('search'))->toBe(SearchSettings::class)
        ->and($registry->getSchema('search', 'SearchSettingsSchema'))->toBe(SearchSettingsSchema::class)
        ->and($registry->getMetadata('search')?->getLabel())->toBe('Search settings')
        ->and($registry->getMetadata('search')?->packageName)->toBe(SearchServiceProvider::$packageName);

    $settingsSurfaces = resolve(ExtensionManagementSurfaceRegistry::class)
        ->surfacesForPackage(SearchServiceProvider::$packageName);

    expect($settingsSurfaces[0]->settingsGroup ?? null)->toBe('search');
});

test('provider registers search logs only through the installed package lifecycle', function (): void {
    InstalledRuntimeState::run(function (): void {
        $manifest = InstalledRuntimeParity::manifest('search');
        InstalledRuntimeTestCase::boot($manifest, false, sourceRoot: dirname(__DIR__, 3));
        expect(CapellCore::getModels())->not->toContain(SearchLog::class);

        InstalledRuntimeTestCase::boot($manifest, true, sourceRoot: dirname(__DIR__, 3));
        expect(CapellCore::getModels())->toContain(SearchLog::class);
    });
});

test('late installation does not expose search commands in an HTTP application', function (): void {
    $root = dirname(__DIR__, 5);
    $process = new Process([PHP_BINARY, '-r', <<<'PHP'
require 'vendor/autoload.php';
$app = new class(getcwd()) extends Illuminate\Foundation\Application {
    #[Override]
    public function runningInConsole(): bool { return false; }
};
$app->instance('config', new Illuminate\Config\Repository);
$app->instance('env', 'testing');
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$events = new Illuminate\Events\Dispatcher($app);
$app->instance('events', $events);
$kernel = new Illuminate\Foundation\Console\Kernel($app, $events);
$app->instance(Illuminate\Contracts\Console\Kernel::class, $kernel);
$app->boot();
$app->bootstrapWith([]);
$kernel->all();
$app->register(Capell\Search\Providers\ConsoleServiceProvider::class);
echo json_encode(array_keys($kernel->all()), JSON_THROW_ON_ERROR);
PHP], $root);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $commands = capell_json_array($process->getOutput());
    $manifest = capell_json_file_array(dirname(__DIR__, 3) . '/capell.json');
    foreach (capell_test_array($manifest['commands']) as $name) {
        expect($commands)->not->toContain($name);
    }
});

test('provider registers configured searchable sources', function (): void {
    config()->set('capell-search.searchables', [
        'extensions' => [
            'label' => 'Extensions',
            'model' => Model::class,
            'type' => 'extension',
            'enabled' => true,
            'weight' => 2.0,
        ],
    ]);

    app()->register(SearchServiceProvider::class);

    /** @var SearchableSourceRegistry $registry */
    $registry = resolve(SearchableSourceRegistry::class);

    expect($registry->get('extensions')?->type)->toBe('extension')
        ->and($registry->get('extensions')?->weight)->toBe(2.0);
});

/** The driver behind the public-read wrapper, so tests assert which engine /search uses. */
function searchProviderDriver(): Search
{
    $search = resolve(Search::class);

    return $search instanceof PubliclyReadableSearch ? $search->unfiltered() : $search;
}

test('search uses Scout automatically when a Scout engine is configured and no search driver is set', function (): void {
    config()->set('capell-search.driver');
    config()->set('scout.driver', 'typesense');

    expect(searchProviderDriver())->toBeInstanceOf(ScoutSearch::class);
});

test('an explicit search driver wins over the automatic Scout choice', function (): void {
    config()->set('scout.driver', 'typesense');

    foreach (['database' => DatabaseSearch::class, 'site_discovery' => SiteDiscoverySearch::class] as $driver => $class) {
        config()->set('capell-search.driver', $driver);

        expect(searchProviderDriver())->toBeInstanceOf($class);
    }
});

test('a configured search driver works on an installed site, whose settings hold the default', function (): void {
    DB::table('settings')->updateOrInsert(
        ['group' => SearchSettings::group(), 'name' => 'driver'],
        ['payload' => json_encode(SearchDriver::SiteDiscovery->value, JSON_THROW_ON_ERROR), 'locked' => false],
    );
    app()->forgetInstance(SearchSettings::class);

    foreach (['database' => DatabaseSearch::class, 'scout' => ScoutSearch::class] as $driver => $class) {
        config()->set('capell-search.driver', $driver);

        expect(searchProviderDriver())->toBeInstanceOf($class);
    }
});

test('search stays off Scout when the Scout engine is local or unset', function (): void {
    config()->set('capell-search.driver');

    foreach ([null, 'collection', 'null', 'database'] as $engine) {
        config()->set('scout.driver', $engine);

        expect(searchProviderDriver())->toBeInstanceOf(SiteDiscoverySearch::class);
    }
});

test('the settings migration default does not block automatic Scout, but a saved driver does', function (): void {
    config()->set('capell-search.driver');
    config()->set('scout.driver', 'typesense');

    $save = function (string $driver): void {
        DB::table('settings')->updateOrInsert(
            ['group' => SearchSettings::group(), 'name' => 'driver'],
            ['payload' => json_encode($driver, JSON_THROW_ON_ERROR), 'locked' => false],
        );
        app()->forgetInstance(SearchSettings::class);
    };

    $save('site_discovery');
    expect(searchProviderDriver())->toBeInstanceOf(ScoutSearch::class);

    $save('database');
    expect(searchProviderDriver())->toBeInstanceOf(DatabaseSearch::class);
});
