<?php

declare(strict_types=1);

namespace Capell\Search\Providers;

use Capell\Core\Contracts\Agent\AgentPageSearch;
use Capell\Core\Data\VendorAssetData;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\Support\Settings\SettingsGroupMetadata;
use Capell\Core\Support\TableName;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Events\FrontendRenderPreparing;
use Capell\Frontend\Http\Middleware\RedirectExtraSlashes;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Search\Actions\FlushSiteDiscoverySearchRegistryAction;
use Capell\Search\Actions\RegisterConfiguredSearchableSourcesAction;
use Capell\Search\Actions\ResolveSearchDriverAction;
use Capell\Search\Actions\ResolveSearchSettingAction;
use Capell\Search\Bridges\SiteDiscovery\SearchGeneratedOutputCoverageSource;
use Capell\Search\Contracts\Search;
use Capell\Search\Drivers\DatabaseSearch;
use Capell\Search\Drivers\ScoutSearch;
use Capell\Search\Drivers\SiteDiscoverySearch;
use Capell\Search\Enums\SearchDriver;
use Capell\Search\Filament\Settings\SearchSettingsSchema;
use Capell\Search\Http\Middleware\AnswerSearchBelowSite;
use Capell\Search\Integrations\Agent\AgentPageSearchAdapter;
use Capell\Search\Models\SearchLog;
use Capell\Search\Settings\SearchSettings;
use Capell\Search\Support\PubliclyReadableSearch;
use Capell\Search\Support\PublicSearchSwitch;
use Capell\Search\Support\RenderHooks\RegisterHeaderSearchHook;
use Capell\Search\Support\SearchableSourceRegistry;
use Capell\Search\Upgrade\CreateSearchLogSecretUpgradeTask;
use Capell\Search\Upgrade\EncryptSearchLogPiiStep;
use Capell\Search\Upgrade\RehashSearchLogsStep;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Override;
use Spatie\LaravelPackageTools\Package;

final class SearchServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-search';

    public static string $packageName = 'capell-app/search';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('capell-search')
            ->hasTranslations();

        if (is_dir(__DIR__ . '/../../resources/views')) {
            $package->hasViews();
        }

        // Publishes resources/dist (the externalised search-modal.js) to
        // public/vendor/capell-search via `vendor:publish --tag=capell-search-assets`,
        // so the search dialog references a cached asset instead of inlining ~34KB
        // of JavaScript on every page.
        if (is_dir(__DIR__ . '/../../resources/dist')) {
            $package->hasAssets();
        }

        if (file_exists(__DIR__ . '/../../database/migrations/2026_05_10_190868_01_create_search_logs_table.php')) {
            $package->hasMigrations([
                '2026_05_10_190868_01_create_search_logs_table',
                '2026_07_12_000001_encrypt_search_log_pii',
                '2026_05_21_000002_add_fulltext_index_to_search_database_table',
                '2026_09_29_120000_remove_implicit_timestamp_updates_from_search',
                '2026_11_11_000001_add_search_reference_to_search_logs',
                '2026_11_23_000001_add_hash_key_id_to_search_logs',
                '2026_11_23_000002_encrypt_plain_text_homepage_search_logs',
                '2026_12_12_000001_convert_search_timestamp_columns_to_datetime',
                '2026_12_13_000001_widen_encrypted_search_log_columns',
                '2026_12_30_000010_index_the_columns_search_looks_up',
            ]);
        }

    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->register(ConsoleServiceProvider::class);
        $this->app->register(AdminServiceProvider::class);
    }

    #[Override]
    public function packageRegistered(): void
    {
        $this->app->singleton(SearchableSourceRegistry::class, function (): SearchableSourceRegistry {
            $registry = new SearchableSourceRegistry;

            RegisterConfiguredSearchableSourcesAction::run($registry);

            return $registry;
        });

        $this->app->scoped(PublicSearchSwitch::class);
        $this->app->tag([EncryptSearchLogPiiStep::class, RehashSearchLogsStep::class], EncryptSearchLogPiiStep::TAG);
        $this->app->tag([CreateSearchLogSecretUpgradeTask::class], CreateSearchLogSecretUpgradeTask::TAG);

        $this->registerSearchBinding();
    }

    #[Override]
    protected function bootPackage(): self
    {
        $this->registerPublicRateLimiters();

        return $this;
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->registerAgentPageSearchBinding();
        CapellCore::registerVendorAsset(VendorAssetData::tailwindSource('resources/views/**/*.blade.php', self::$packageName));

        $this
            ->registerRoutes()
            ->registerSearchBelowSites()
            ->registerModels()
            ->registerRegistryInvalidation()
            ->registerSettings()
            ->registerGeneratedOutputCoverage()
            ->registerProtectedTables();

        if (! class_exists(RegisterHeaderSearchHook::class) || ! $this->app->bound(FrontendHookRegistrar::class)) {
            return;
        }

        resolve(FrontendHookRegistrar::class)->contribute(
            location: RenderHookLocation::HeaderAfter,
            extension: new RegisterHeaderSearchHook,
            owner: 'capell-app/search',
            key: 'header-search',
            scenario: 'theme-foundation-header-actions',
            target: 'capell-navigation::components.header.navigation',
            cacheSafe: true,
        );

        $this->app->make(Dispatcher::class)->listen(FrontendRenderPreparing::class, function (FrontendRenderPreparing $event): void {
            $event->context->setFrontendData(
                'search.enabled',
                ResolveSearchSettingAction::run('enabled', 'capell-search.enabled', true),
            );
            $event->context->setFrontendData(
                'search.header.enabled',
                ResolveSearchSettingAction::run('enabled', 'capell-search.enabled', true),
            );
            $event->context->setFrontendData(
                'search.header.visible',
                ResolveSearchSettingAction::run('show_header_search', 'capell-search.show_header_search', true),
            );
        });
    }

    private static function configuredRateLimit(string $key, int $default): int
    {
        $value = config($key, $default);

        return max(1, is_int($value) ? $value : $default);
    }

    /**
     * Content that decides what the built-in page index can return: any change flushes the cached registry.
     */
    private function registerRegistryInvalidation(): self
    {
        $flush = static function (): void {
            // After commit, so a search cannot rebuild from pre-commit data and cache it under the new version.
            DB::afterCommit(static fn () => FlushSiteDiscoverySearchRegistryAction::run());
        };

        foreach ([Page::class, PageUrl::class, Translation::class, Layout::class, Site::class, SiteDomain::class, Language::class] as $model) {
            if (! class_exists($model)) {
                continue;
            }

            $model::saved($flush);
            $model::deleted($flush);
        }

        // A widget that expires or is switched off hides page text too, and names the layouts it is on.
        Event::listen(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use ($flush): void {
            if (array_any($event->surrogateKeys, static fn (string $key): bool => str_starts_with($key, 'layout-'))) {
                $flush();
            }
        });

        return $this;
    }

    private function registerRoutes(): self
    {
        RouteGroupIsolation::run($this->app->make(Router::class), function (): void {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/web.php');
        });

        return $this;
    }

    private function registerSearchBelowSites(): self
    {
        // Before the language, the session and the page cache: the search route brings its own.
        $this->callAfterResolving(
            FrontendRouteMiddlewareRegistry::class,
            static fn (FrontendRouteMiddlewareRegistry $registry): FrontendRouteMiddlewareRegistry => $registry->insertBefore(
                RedirectExtraSlashes::class,
                [AnswerSearchBelowSite::class],
            ),
        );

        return $this;
    }

    private function registerPublicRateLimiters(): void
    {
        $searchName = config('capell-search.rate_limiter', 'capell-search-requests');

        RateLimiter::for(is_string($searchName) ? $searchName : 'capell-search-requests', static fn (Request $request): Limit => Limit::perMinute(
            self::configuredRateLimit('capell-search.rate_limit.per_minute', 30),
        )->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        $name = config('capell-search.autocomplete.rate_limiter', 'capell-search-autocomplete');

        RateLimiter::for(is_string($name) ? $name : 'capell-search-autocomplete', static fn (Request $request): Limit => Limit::perMinute(
            self::configuredRateLimit('capell-search.autocomplete.rate_limit.per_minute', 120),
        )->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        $clickName = config('capell-search.click_tracking.rate_limiter', 'capell-search-clicks');

        RateLimiter::for(is_string($clickName) ? $clickName : 'capell-search-clicks', static fn (Request $request): Limit => Limit::perMinute(
            self::configuredRateLimit('capell-search.click_tracking.rate_limit.per_minute', 60),
        )->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
    }

    private function registerSearchBinding(): self
    {
        if (! interface_exists(Search::class)) {
            return $this;
        }

        if (! class_exists(DatabaseSearch::class)) {
            return $this;
        }

        $this->app->bind(Search::class, function (Application $app): Search {
            $driver = $this->resolveDriver();

            if ($driver === 'scout' && class_exists(ScoutSearch::class)) {
                return new ScoutSearch(
                    registry: $app->make(SearchableSourceRegistry::class),
                    excerptLength: config('capell-search.excerpt_length', 200),
                );
            }

            if ($driver === SearchDriver::SiteDiscovery->value && class_exists(SiteDiscoverySearch::class)) {
                return new SiteDiscoverySearch(
                    excerptLength: config('capell-search.excerpt_length', 200),
                );
            }

            return new DatabaseSearch(
                db: $app->make(ConnectionResolverInterface::class)->connection(),
                table: TableName::resolve(Config::string('capell-search.database.table', 'pages')),
                columns: config('capell-search.database.columns', ['title', 'excerpt', 'body']),
                columnWeights: $this->columnWeights(config('capell-search.database.column_weights', [])),
                urlColumn: config('capell-search.database.url_column', 'slug'),
                typeColumn: config('capell-search.database.type_column', 'type'),
                titleColumn: config('capell-search.database.title_column', 'title'),
                excerptColumn: config('capell-search.database.excerpt_column', 'excerpt'),
                bodyColumn: config('capell-search.database.body_column', 'body'),
                siteColumn: config('capell-search.database.site_column', 'site_id'),
                languageColumn: config('capell-search.database.language_column', 'language_id'),
                statusColumn: config('capell-search.database.status_column', 'status'),
                publishedStatus: config('capell-search.database.published_status', 'published'),
            );
        });

        // Wrap whichever implementation ends up bound, including a host's own.
        $this->app->extend(Search::class, static fn (Search $search, Application $app): Search => $search instanceof PubliclyReadableSearch
            ? $search
            : new PubliclyReadableSearch($search, $app->make(PublicPageReadEligibilityRegistry::class)));

        return $this;
    }

    private function registerAgentPageSearchBinding(): self
    {
        if (! interface_exists(AgentPageSearch::class) || ! class_exists(AgentPageSearchAdapter::class)) {
            return $this;
        }

        $this->app->bindIf(AgentPageSearch::class, function (Application $app): AgentPageSearch {
            $perPage = ResolveSearchSettingAction::run(
                'results_per_page',
                'capell-search.results_per_page',
                10,
            );

            $search = $app->make(Search::class);

            // The Core agent boundary filters, pages and links readable results
            // itself; scanning them here as well would repeat every bounded read.
            return new AgentPageSearchAdapter(
                search: $search instanceof PubliclyReadableSearch ? $search->unfiltered() : $search,
                perPage: is_int($perPage) ? max(1, min(100, $perPage)) : 10,
            );
        });

        return $this;
    }

    /**
     * @return array<string, float|int|string>
     */
    private function columnWeights(mixed $columnWeights): array
    {
        if (! is_array($columnWeights)) {
            return [];
        }

        $weights = [];

        foreach ($columnWeights as $column => $weight) {
            if (! is_string($column)) {
                continue;
            }

            if (is_float($weight) || is_int($weight) || is_string($weight)) {
                $weights[$column] = $weight;
            }
        }

        return $weights;
    }

    private function resolveDriver(): string
    {
        return ResolveSearchDriverAction::run();
    }

    private function registerModels(): self
    {
        if (! class_exists(SearchLog::class)) {
            return $this;
        }

        $this->surface()->models([SearchLog::class]);

        return $this;
    }

    private function registerSettings(): self
    {
        if (! class_exists(SearchSettings::class) || ! class_exists(SearchSettingsSchema::class)) {
            return $this;
        }

        $this->surface()->settingsClass('search', SearchSettings::class);
        $this->surface()->settingsSchema('search', SearchSettingsSchema::class);

        $this->surface()->settingsMetadata(new SettingsGroupMetadata(
            group: 'search',
            label: 'capell-search::settings.title',
            icon: Heroicon::OutlinedMagnifyingGlass,
            navigationGroup: 'settings',
            navigationSort: 95,
            packageName: self::$packageName,
        ));

        return $this;
    }

    private function registerProtectedTables(): self
    {
        CapellCore::registerProtectedTable(fn (): string => TableName::resolve(Config::string('capell-search.logs.table_name', 'search_logs')));

        return $this;
    }

    private function registerGeneratedOutputCoverage(): self
    {
        if (! CapellCore::isPackageAvailable('capell-app/site-discovery')) {
            return $this;
        }

        SearchGeneratedOutputCoverageSource::register($this->app);

        return $this;
    }
}
