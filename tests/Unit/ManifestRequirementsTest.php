<?php

declare(strict_types=1);

use Capell\Core\Contracts\Agent\DefinesAgentTool;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionFilamentWidget;
use Capell\Core\Contracts\Extensions\RegistersExtensionRoute;
use Capell\Core\Contracts\Extensions\RegistersExtensionSetting;
use Capell\Core\Contracts\Extensions\RunsScheduledExtensionJob;
use Capell\Search\Actions\ApplySearchResultEnhancementsAction;
use Capell\Search\Actions\BuildTopClickedResultsQueryAction;
use Capell\Search\Actions\BuildTopSearchesQueryAction;
use Capell\Search\Actions\BuildTrendingSearchesQueryAction;
use Capell\Search\Actions\BuildZeroResultSearchesQueryAction;
use Capell\Search\Actions\CreatePromotedResultFromZeroResultSearchAction;
use Capell\Search\Actions\CreateSynonymFromZeroResultSearchAction;
use Capell\Search\Actions\FlushScoutSearchSourcesAction;
use Capell\Search\Actions\IndexScoutSearchSourcesAction;
use Capell\Search\Actions\ResolveExpandedSearchQueriesAction;
use Capell\Search\Actions\ResolvePromotedSearchResultsAction;
use Capell\Search\Actions\RunSearchAction;
use Capell\Search\Console\Commands\FlushSearchCommand;
use Capell\Search\Console\Commands\IndexSearchCommand;
use Capell\Search\Console\Commands\PurgeSearchLogsCommand;
use Capell\Search\Console\Commands\RehashSearchLogsCommand;
use Capell\Search\Console\Commands\SeedSearchScreenshotFixtureCommand;
use Capell\Search\Filament\Pages\SearchSettingsPage;
use Capell\Search\Filament\Widgets\TopSearchesFilamentWidget;
use Capell\Search\Filament\Widgets\TrendingSearchesFilamentWidget;
use Capell\Search\Filament\Widgets\ZeroResultSearchesFilamentWidget;
use Capell\Search\Health\SearchHealthCheck;
use Capell\Search\Manifest\SearchAgentToolContribution;
use Capell\Search\Manifest\SearchConsoleCommandsContribution;
use Capell\Search\Manifest\SearchFrontendRouteContribution;
use Capell\Search\Manifest\SearchHealthContribution;
use Capell\Search\Manifest\SearchLogModelContribution;
use Capell\Search\Manifest\SearchLogPurgeScheduleContribution;
use Capell\Search\Manifest\SearchOverviewStatsContribution;
use Capell\Search\Manifest\SearchSettingsContribution;
use Capell\Search\Manifest\SearchSettingsPageContribution;
use Capell\Search\Manifest\TopSearchesWidgetContribution;
use Capell\Search\Manifest\TrendingSearchesWidgetContribution;
use Capell\Search\Manifest\ZeroResultSearchesWidgetContribution;
use Capell\Search\Models\SearchLog;
use Capell\Search\Settings\SearchSettings;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use Pest\Expectation;

it('requires the Core release that owns full-text compatibility cache invalidation', function (): void {
    $composer = capell_json_file_array(__DIR__ . '/../../composer.json');

    $constraint = data_get($composer, 'require.capell-app/core');
    throw_unless(is_string($constraint), RuntimeException::class, 'Search must declare its Core constraint.');
    $parser = new VersionParser;

    expect(Intervals::isSubsetOf($parser->parseConstraints($constraint), $parser->parseConstraints('>=1.0.25')))->toBeTrue();
});

it('declares implemented search gap features contributions and actions', function (): void {
    $manifest = capell_json_file_array(__DIR__ . '/../../capell.json');
    $screenshots = data_get($manifest, 'marketplace.screenshots', []);

    throw_unless(is_array($screenshots), RuntimeException::class, 'Search screenshots must be an array.');

    $screenshotPaths = array_map(
        static function (mixed $screenshot): string {
            throw_unless(is_array($screenshot), RuntimeException::class, 'Search screenshot entries must be arrays.');

            $path = $screenshot['path'] ?? null;

            throw_unless(is_string($path), RuntimeException::class, 'Search screenshot paths must be strings.');

            return __DIR__ . '/../../' . $path;
        },
        $screenshots,
    );

    assertCapellPackageDescription('search', $manifest);

    expect(data_get($manifest, 'description'))->toContain('synonyms')
        ->and(data_get($manifest, 'marketplace.summary'))->toBeString()->not->toBeEmpty()
        ->and($screenshotPaths)->each(fn (Expectation $path): Expectation => $path->toBeFile())
        ->and(data_get($manifest, 'dependencies.supports'))->toContain('capell-app/site-discovery')
        ->and(data_get($manifest, 'commands.flush'))->toBe('search:flush')
        ->and(data_get($manifest, 'commands.index'))->toBe('search:index')
        ->and(data_get($manifest, 'commands.purge'))->toBe('search:purge')
        ->and(data_get($manifest, 'commands.rehashLogs'))->toBe('search:rehash-logs')
        ->and(data_get($manifest, 'settings'))->toContain(SearchSettings::class)
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'route',
            'class' => SearchFrontendRouteContribution::class,
            'routes' => [
                'capell-frontend.search',
                'capell-frontend.search.autocomplete',
                'capell-frontend.search.click',
            ],
            'surface' => 'frontend',
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'agent-capability',
            'class' => SearchAgentToolContribution::class,
            'providerBucket' => 'runtime',
            'context' => 'public',
            'surface' => 'frontend',
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'model',
            'class' => SearchLogModelContribution::class,
            'modelClass' => SearchLog::class,
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'dashboard-widget',
            'class' => TopSearchesWidgetContribution::class,
            'widgetClass' => TopSearchesFilamentWidget::class,
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'dashboard-widget',
            'class' => TrendingSearchesWidgetContribution::class,
            'widgetClass' => TrendingSearchesFilamentWidget::class,
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'dashboard-widget',
            'class' => ZeroResultSearchesWidgetContribution::class,
            'widgetClass' => ZeroResultSearchesFilamentWidget::class,
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'overview-stat',
            'class' => SearchOverviewStatsContribution::class,
            'keys' => [
                'overview-stat:search_overview',
                'overview-stat:search_overview.unique_queries',
                'overview-stat:search_overview.zero_result_rate',
            ],
        ])
        ->and($manifest['contributes'])->toContain([
            'type' => 'admin-page',
            'label' => 'Search settings',
            'class' => SearchSettingsPageContribution::class,
            'pageClass' => SearchSettingsPage::class,
            'labelKey' => 'capell-search::settings.title',
            'settingsGroup' => 'search',
        ])
        ->and($manifest['contributes'])->toContain([
            'type' => 'scheduled-job',
            'class' => SearchLogPurgeScheduleContribution::class,
            'command' => 'search:purge',
            'frequency' => 'monthly',
        ])
        ->and($manifest['contributes'])->toContain([
            'type' => 'console-command',
            'class' => SearchConsoleCommandsContribution::class,
            'commands' => ['search:index', 'search:flush', 'search:purge', 'search:rehash-logs', 'capell:search:screenshot-fixture'],
            'commandClasses' => [
                IndexSearchCommand::class,
                FlushSearchCommand::class,
                PurgeSearchLogsCommand::class,
                RehashSearchLogsCommand::class,
                SeedSearchScreenshotFixtureCommand::class,
            ],
        ])
        ->and($manifest['contributes'])->toContain([
            'type' => 'setting',
            'class' => SearchSettingsContribution::class,
            'settingsClass' => SearchSettings::class,
            'settingsGroup' => 'search',
        ])
        ->and($manifest['contributes'])->toContain([
            'type' => 'health-check',
            'class' => SearchHealthContribution::class,
            'checkClass' => SearchHealthCheck::class,
        ])
        ->and(data_get($manifest, 'actions'))->toHaveKey('applySearchResultEnhancements', ApplySearchResultEnhancementsAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('buildTopClickedResultsQuery', BuildTopClickedResultsQueryAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('buildTopSearchesQuery', BuildTopSearchesQueryAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('buildTrendingSearchesQuery', BuildTrendingSearchesQueryAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('buildZeroResultSearchesQuery', BuildZeroResultSearchesQueryAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('createPromotedResultFromZeroResultSearch', CreatePromotedResultFromZeroResultSearchAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('createSynonymFromZeroResultSearch', CreateSynonymFromZeroResultSearchAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('flushScoutSearchSources', FlushScoutSearchSourcesAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('indexScoutSearchSources', IndexScoutSearchSourcesAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('resolveExpandedSearchQueries', ResolveExpandedSearchQueriesAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('resolvePromotedSearchResults', ResolvePromotedSearchResultsAction::class)
        ->and(data_get($manifest, 'actions'))->toHaveKey('runSearch', RunSearchAction::class)
        ->and(data_get($manifest, 'capabilities'))->toContain(
            'search-site-discovery-indexing',
        )
        ->and(class_implements(SearchAgentToolContribution::class))->toContain(DefinesAgentTool::class)
        ->and(SearchAgentToolContribution::agentToolDefinition()->toPublicArray())->toBe([
            'name' => 'site.search',
            'description' => __('capell-search::agent.tools.site_search'),
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['q' => ['type' => 'string', 'maxLength' => 200]],
                'required' => ['q'],
                'additionalProperties' => false,
            ],
            'outputSchema' => ['type' => 'object'],
            'effect' => 'read',
            'binding' => ['type' => 'endpoint', 'target' => '/agent/v1/search'],
        ])
        ->and(class_implements(SearchFrontendRouteContribution::class))->toContain(RegistersExtensionRoute::class)
        ->and(class_implements(TopSearchesWidgetContribution::class))->toContain(RegistersExtensionFilamentWidget::class)
        ->and(class_implements(TrendingSearchesWidgetContribution::class))->toContain(RegistersExtensionFilamentWidget::class)
        ->and(class_implements(ZeroResultSearchesWidgetContribution::class))->toContain(RegistersExtensionFilamentWidget::class)
        ->and(class_implements(SearchOverviewStatsContribution::class))->toContain(RegistersExtensionFilamentWidget::class)
        ->and(class_implements(SearchSettingsPageContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(SearchLogPurgeScheduleContribution::class))->toContain(RunsScheduledExtensionJob::class)
        ->and(class_implements(SearchConsoleCommandsContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(SearchSettingsContribution::class))->toContain(RegistersExtensionSetting::class)
        ->and(class_implements(SearchHealthContribution::class))->toContain(ChecksExtensionHealth::class)
        ->and(data_get($manifest, 'contributionTraceability.deferredContributions'))->not->toContain('admin-page')
        ->not->toContain('console-command')
        ->not->toContain('dashboard-widget')
        ->not->toContain('health-check')
        ->not->toContain('model')
        ->not->toContain('overview-stat')
        ->not->toContain('route')
        ->not->toContain('scheduled-job')
        ->not->toContain('setting');
});
