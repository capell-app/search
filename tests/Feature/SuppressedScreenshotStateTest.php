<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Navigation\Enums\NavigationHandle;
use Capell\Navigation\Models\Navigation;
use Capell\Search\Actions\SeedSearchScreenshotFixtureAction;
use Capell\Search\Http\Controllers\SearchController;
use Capell\Tests\Support\CapellManifest;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\ScreenshotManifest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Livewire\Blaze\Blaze;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin(['email' => 'admin@example.com']);
});

it('reaches the package specific settings form', function (): void {
    $this->actingAsAdmin();
    $this->get(searchSuppressedCaptureUrl('search-settings-screen'))->assertOk()->assertSee('results_per_page')->assertSee('log_retention_days');
});

it('serves a real header control and indexed autocomplete results', function (): void {
    $domain = SiteDomain::factory()->default()->create();
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

    try {
        $page = resolve(SeedSearchScreenshotFixtureAction::class)->handle();
        resolve(SeedSearchScreenshotFixtureAction::class)->handle();
        $request = Request::create('/search/autocomplete', 'GET', ['q' => 'Capell publishing guide']);
        $request->attributes->set('site', $page->site);
        $site = $page->site;
        throw_unless($site instanceof Site, RuntimeException::class, 'The Search screenshot page has no site.');
        $request->attributes->set('language', $site->language);
        $response = resolve(SearchController::class)->autocomplete($request);
        expect(collect(searchAutocompleteResults($response->getData(true)))->pluck('title')->all())->toContain('Capell publishing guide');
        // Theme Foundation mounts the header search control in the primary navigation's
        // header actions, which render only for a site with a populated main menu, as the
        // screenshot application's demo site has. A bare factory site has none.
        Navigation::factory()->site($site)->language($site->language)->items(collect([$page]))->create(['key' => NavigationHandle::Main->value]);
        $this->get(searchSuppressedCaptureUrl('header-search-field'))->assertOk()->assertSee('data-site-search-trigger', false)->assertSee('data-site-search-input', false)->assertSee('publishing guide');
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv('CAPELL_SCREENSHOT_APP_PATH');
    }
});

it('renders the public search fixture with an indexed result inside the frontend shell', function (): void {
    expect(Blaze::isEnabled())->toBeTrue();

    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    $site = Site::factory()->withTranslations()->create();
    SiteDomain::factory()->site($site)->language($site->language)->default()->create();
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

    try {
        // Exercise the seeded preview cache and then a repeated public render.
        for ($render = 0; $render < 2; $render++) {
            $this->get('/screenshot-fixtures/search/results?q=Capell+publishing+guide')
                ->assertOk()
                ->assertSee('Capell publishing guide')
                ->assertSee('search-layout', false)
                ->assertDontSee('data-capell-authoring', false)
                ->assertDontSee('$__blaze', false)
                ->assertDontSee('capell-app/search', false);

            expect(Blaze::isEnabled())->toBeTrue();
        }

        $entry = ScreenshotManifest::entry(__DIR__ . '/../../docs/screenshots.json', 'frontend-search-results-page');
        expect($entry['target'] ?? null)->toBe('/screenshot-fixtures/search/results')
            ->and($entry['url'] ?? null)->toBe('/search?q=Capell+publishing+guide');
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv('CAPELL_SCREENSHOT_APP_PATH');
    }
});

it('refuses the public search fixtures in a selected application that is not disposable', function (): void {
    // The header and results routes had no guard of their own and relied on the seed action throwing inside them.
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    $application = sys_get_temp_dir() . '/capell-not-disposable-' . bin2hex(random_bytes(6));
    mkdir($application, 0700);
    $basePath = base_path();
    $previous = ['CAPELL_SCREENSHOT_FIXTURE' => getenv('CAPELL_SCREENSHOT_FIXTURE'), 'CAPELL_SCREENSHOT_APP_PATH' => getenv('CAPELL_SCREENSHOT_APP_PATH')];
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . $application);
    app()->setBasePath((string) realpath($application));

    try {
        expect(app()->environment())->toBe('testing');
        $this->get('/screenshot-fixtures/search/header')->assertForbidden();
        $this->get('/screenshot-fixtures/search/results?q=Capell+publishing+guide')->assertForbidden();
        expect(Page::query()->where('name', 'Capell publishing guide')->exists())->toBeFalse();
    } finally {
        app()->setBasePath($basePath);
        rmdir($application);
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
});

it('declares the screenshot seed command in both manifests', function (): void {
    $manifestPath = __DIR__ . '/../../capell.json';
    $screenshotsPath = __DIR__ . '/../../docs/screenshots.json';
    $command = 'capell:search:screenshot-fixture';
    expect(CapellManifest::screenshotFixtureCommand($manifestPath))->toBe($command)
        ->and(ScreenshotManifest::fixtureCommands($screenshotsPath))->toContain($command)
        ->and(CapellManifest::consoleCommandNames($manifestPath))->toContain($command)
        ->and(Artisan::all())->toHaveKey($command);
    $this->artisan($command)->assertFailed();
});

function searchSuppressedCaptureUrl(string $key): string
{
    return ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', $key);
}

/**
 * @return list<array<array-key, mixed>>
 */
function searchAutocompleteResults(mixed $payload): array
{
    if (! is_array($payload) || ! is_array($payload['results'] ?? null)) {
        throw new RuntimeException('Search autocomplete did not return a results list.');
    }

    $results = [];

    foreach ($payload['results'] as $result) {
        if (! is_array($result)) {
            throw new RuntimeException('Search autocomplete returned a non-object result.');
        }

        $results[] = $result;
    }

    return $results;
}

it('rejects an invalid explicit site selector before fixture writes', function (): void {
    Site::factory()->withTranslations()->create();
    $previous = getenv('CAPELL_SCREENSHOT_SITE_ID');
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_SITE_ID=invalid');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    $before = Page::query()->count();
    try {
        expect(fn () => resolve(SeedSearchScreenshotFixtureAction::class)->handle())->toThrow(RuntimeException::class, 'valid selected site')
            ->and(Page::query()->count())->toBe($before);
    } finally {
        putenv($previous === false ? 'CAPELL_SCREENSHOT_SITE_ID' : 'CAPELL_SCREENSHOT_SITE_ID=' . $previous);
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
    }
});
