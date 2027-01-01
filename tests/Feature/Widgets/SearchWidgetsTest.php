<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Search\Actions\SeedSearchScreenshotWidgetAction;
use Capell\Search\Filament\Settings\Contributors\SearchDashboardSettingsContributor;
use Capell\Search\Filament\Widgets\TopSearchesFilamentWidget;
use Capell\Search\Filament\Widgets\TrendingSearchesFilamentWidget;
use Capell\Search\Filament\Widgets\ZeroResultSearchesFilamentWidget;
use Capell\Search\Models\SearchLog;
use Capell\Search\Tests\Support\SearchLogsTable;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\Tests\Support\ScreenshotManifest;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

uses(UsesIsolatedMigrationDatabase::class);

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-search.logs.table_name', 'search_logs');

    SearchLogsTable::recreate();

    SearchLog::factory()->create([
        'query' => 'Laravel',
        'normalized_query' => 'laravel',
        'results_count' => 5,
        'searched_at' => now()->subDay(),
    ]);
    SearchLog::factory()->create([
        'query' => 'Missing page',
        'normalized_query' => 'missing page',
        'results_count' => 0,
        'searched_at' => now()->subDay(),
    ]);
});

afterEach(function (): void {
    Schema::dropIfExists('search_logs');
});

test('dashboard settings contributor exposes site search widget keys', function (): void {
    $keys = collect((new SearchDashboardSettingsContributor)->settingsKeys())->pluck('key')->all();

    expect($keys)->toBe([
        'search_overview',
        'top_searches',
        'trending_searches',
        'zero_result_searches',
    ]);
});

test('search evidence renders different real widget states from the same query logs', function (): void {
    $this->actingAsAdmin();

    $previousPath = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    try {
        (new SeedSearchScreenshotWidgetAction)->handle();
        expect(SearchLog::all()->pluck('query')->intersect([
            'Screenshot publishing guide',
            'Screenshot missing guide',
            'Screenshot SEO audit',
            'Screenshot theme setup',
            'Screenshot block library',
            'Screenshot page editor',
        ])->count())->toBe(6);
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv($previousPath === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $previousPath);
    }

    $top = Livewire::test(TopSearchesFilamentWidget::class)
        ->assertSee('Top searches')->assertSee('Screenshot publishing guide')->assertSee('Screenshot missing guide')->html();
    $trending = Livewire::test(TrendingSearchesFilamentWidget::class)
        ->assertSee('Trending searches')->assertSee('Trend')->html();
    $zero = Livewire::test(ZeroResultSearchesFilamentWidget::class)
        ->assertSee('Zero result searches')->assertSee('Screenshot missing guide')->assertDontSee('Screenshot publishing guide')->html();

    expect($top)->not->toBe($trending)
        ->and($zero)->not->toBe($top)->not->toBe($trending);
});

test('widget fixture routes render their own populated component instead of the dashboard', function (): void {
    $this->actingAsAdmin();
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    View::addNamespace('workbench', dirname(__DIR__, 5) . '/workbench/resources/views');
    require dirname(__DIR__, 3) . '/workbench/routes/screenshot-fixtures.php';
    $previousPath = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');

    try {
        $this->get('/screenshot-fixtures/search/widgets/top')->assertOk()->assertSee('Top searches')->assertSee('Screenshot publishing guide')->assertDontSee('Trending searches')->assertSee('fi-layout', false)->assertSee('fi-page-header', false);
        $this->get('/screenshot-fixtures/search/widgets/trending')->assertOk()->assertSee('Trending searches')->assertSee('Screenshot publishing guide')->assertDontSee('Zero result searches');
        $this->get('/screenshot-fixtures/search/widgets/zero-results')->assertOk()->assertSee('Zero result searches')->assertSee('Screenshot missing guide')->assertDontSee('Screenshot publishing guide');

        $entry = ScreenshotManifest::entry(dirname(__DIR__, 3) . '/docs/screenshots.json', 'top-searches-widget');
        expect($entry['waitFor'] ?? null)->toBe('.fi-page:has(.fi-ta:has-text("Top searches")) tbody tr');
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv($previousPath === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $previousPath);
    }
});

test('widget fixture routes stay closed in a selected application that is not disposable', function (): void {
    // The route's own environment precheck is gone: AssertScreenshotFixtureEnvironmentAction alone must refuse it.
    $this->actingAsAdmin();
    View::addNamespace('workbench', dirname(__DIR__, 5) . '/workbench/resources/views');
    require dirname(__DIR__, 3) . '/workbench/routes/screenshot-fixtures.php';
    $application = sys_get_temp_dir() . '/capell-not-disposable-' . bin2hex(random_bytes(6));
    mkdir($application, 0700);
    $basePath = base_path();
    $previous = ['CAPELL_SCREENSHOT_FIXTURE' => getenv('CAPELL_SCREENSHOT_FIXTURE'), 'CAPELL_SCREENSHOT_APP_PATH' => getenv('CAPELL_SCREENSHOT_APP_PATH')];
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . $application);
    app()->setBasePath((string) realpath($application));

    $logs = SearchLog::query()->count();

    try {
        expect(app()->environment())->toBe('testing');
        $this->get('/screenshot-fixtures/search/widgets/top')->assertInternalServerError();
        expect(SearchLog::query()->count())->toBe($logs);
    } finally {
        app()->setBasePath($basePath);
        rmdir($application);
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
});

test('site search contributes overview stats instead of an overview widget', function (): void {
    $stats = collect(CapellAdmin::getOverviewStats(false));

    expect($stats->pluck('key')->all())->toContain(
        'search_overview',
        'search_overview.unique_queries',
        'search_overview.zero_result_rate',
    );
});

test('site search overview stat cache stays scoped to the current request', function (): void {
    app()->instance('request', Request::create('/admin/search/first'));

    $firstRequestStat = collect(CapellAdmin::getOverviewStats(false))
        ->firstWhere('key', 'search_overview');

    SearchLog::factory()->create([
        'query' => 'Fresh query',
        'normalized_query' => 'fresh query',
        'results_count' => 3,
        'searched_at' => now(),
    ]);

    app()->instance('request', Request::create('/admin/search/second'));

    $secondRequestStat = collect(CapellAdmin::getOverviewStats(false))
        ->firstWhere('key', 'search_overview');

    expect($firstRequestStat?->value)->toBe('2')
        ->and($secondRequestStat?->value)->toBe('3');
});

test('the number of different searches has a name of its own on the overview', function (): void {
    $labels = collect(CapellAdmin::getOverviewStats(false))
        ->filter(static fn (object $stat): bool => str_starts_with($stat->key, 'search_overview'))
        ->map(static fn (object $stat): string => $stat->label)
        ->values()
        ->all();

    expect($labels)->toHaveCount(3)
        ->and($labels)->toBe(array_values(array_unique($labels)))
        ->and($labels)->not->toContain(__('capell-search::dashboard.query'));
});
