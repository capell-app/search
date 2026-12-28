<?php

declare(strict_types=1);

use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Actions\Performance\RecordExtensionRenderContributionAction;
use Capell\Frontend\Actions\Performance\RecordManifestRenderContributionAction;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Search\Settings\SearchSettings;
use Capell\Search\Support\RenderHooks\RegisterHeaderSearchHook;
use Capell\Tests\Support\JavaScriptScenario;
use Illuminate\Http\Request;

it('records one anonymous click without delaying navigation from either shipped search module', function (): void {
    $root = dirname(__DIR__, 2);
    foreach (['resources/js/search-modal.js', 'resources/dist/search-modal.js'] as $module) {
        JavaScriptScenario::run($root . '/tests/Support/click-beacon-outcomes.mjs', $root . '/' . $module);
    }
});

it('registers an icon-triggered header search modal', function (): void {
    Frontend::setFrontendData(
        'runtimeManifest',
        FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::FullLivewire),
    );

    $registry = new RenderHookRegistry;

    $registry->registerExtension(
        location: RenderHookLocation::HeaderAfter,
        extension: new RegisterHeaderSearchHook,
    );

    $html = $registry->renderAll(RenderHookLocation::HeaderAfter);

    expect($html)
        ->toContain('aria-controls="site-header-search-dialog"')
        ->toContain('role="dialog"')
        ->toContain('id="site-header-search-dialog"')
        ->toContain('role="combobox"')
        ->toContain('role="listbox"')
        ->toContain(route('capell-frontend.search.autocomplete', absolute: false))
        ->toContain(route('capell-frontend.search.click', absolute: false))
        ->toContain('data-site-search-trigger')
        ->toContain('data-site-search-debounce-ms')
        ->toContain('data-site-search-suggestions-template')
        ->toContain('vendor/capell-search/search-modal.js')
        ->not()->toContain('id="site-search-query"')
        ->not()->toContain('x-data')
        ->not()->toContain('x-ref');
});

it('opens the search window over a plain dark layer', function (): void {
    // Catches: a blur over the whole page, which a phone or an older computer redraws slowly while the visitor types.
    $html = view('capell-search::components.header.search-dialog')->render();

    expect($html)->toContain('bg-black/70')->not->toContain('backdrop-blur');
});

test('header search hook renders a real package view', function (): void {
    Frontend::setFrontendData(
        'runtimeManifest',
        FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::FullLivewire),
    );

    $html = view('capell-search::components.header.search-modal')->render();

    expect($html)
        ->toContain('role="search"')
        ->toContain(route('capell-frontend.search', absolute: false))
        ->toContain('type="search"')
        ->toContain('Search')
        ->toContain('placeholder="Search this site"')
        ->toContain('data-site-search-results')
        ->toContain('hidden')
        ->toContain(route('capell-frontend.search.autocomplete', absolute: false))
        ->toContain(route('capell-frontend.search.click', absolute: false));
});

it('hides and restores the header integration and the public search routes when the enable setting changes', function (): void {
    $this->registerAndMigrateSettings(['2026_05_10_190869_01_add_search_settings'], dirname(__DIR__, 2) . '/database/settings');
    $origin = SiteRequestTargetData::fromUrl(route('capell-frontend.search'))->origin;
    SiteDomain::factory()->createOne(['domain' => $origin->host, 'scheme' => $origin->scheme, 'port' => $origin->effectivePort, 'path' => null]);
    $registry = new RenderHookRegistry;
    $registry->registerExtension(location: RenderHookLocation::HeaderAfter, extension: new RegisterHeaderSearchHook);
    foreach ([false, true] as $enabled) {
        $settings = resolve(SearchSettings::class);
        $settings->enabled = $enabled;
        $settings->show_header_search = true;
        $settings->save();
        Frontend::setFrontendData('search.header.enabled', null);
        Frontend::setFrontendData('search.header.visible', null);
        $html = $registry->renderAll(RenderHookLocation::HeaderAfter);
        config()->set('capell-search.page_view', 'capell-search::components.form');
        if ($enabled) {
            $this->get(route('capell-frontend.search', ['q' => 'Capell'], false))->assertOk()->assertSee('type="search"', false);
            $this->getJson(route('capell-frontend.search.autocomplete', ['q' => 'Capell'], false))->assertOk()->assertJsonPath('query', 'Capell')->assertJsonStructure(['results']);
            expect($html)->toContain('data-site-search-trigger');
        } else {
            expect($html)->toBe('');
            $this->get(route('capell-frontend.search', ['q' => 'Capell'], false))->assertNotFound();
            $this->getJson(route('capell-frontend.search.autocomplete', ['q' => 'Capell'], false))->assertNotFound();
            $this->postJson(route('capell-frontend.search.click', [], false), ['query' => 'Capell'])->assertNotFound();
        }
    }
});

// Bug caught: the manifest called all of Search private, so its header button kept every page out of the page cache. The
// shortcut hint also followed the browser that drew the page, which a stored page would have shown to everyone.
it('lets a page with the header search be stored, and draws the same button for every browser', function (): void {
    $draw = static function (string $agent): string {
        app()->instance('request', Request::create('/', server: ['HTTP_USER_AGENT' => $agent]));
        $output = view('capell-search::components.header.search-modal', ['showTriggerLabel' => true])->render();
        RecordManifestRenderContributionAction::run('capell-app/search', 'render-hook', RegisterHeaderSearchHook::class, 1.0, renderedOutput: $output);

        return $output;
    };

    $windows = $draw('Mozilla/5.0 (Windows NT 10.0)');
    [$recorded] = resolve(RecordExtensionRenderContributionAction::class)->recorded();
    $mac = $draw('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)');

    expect($recorded->cacheable)->toBeTrue()
        ->and($recorded->sensitiveOutput)->toBeFalse()
        ->and($windows)->toContain('data-site-search-shortcut', 'Ctrl K')
        ->and($mac)->toBe($windows);
});

it('refreshes stored pages when the search settings are saved', function (): void {
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(data_get($manifest, 'performance.cacheSafety.invalidationSources'))->toContain(['settings' => SearchSettings::class]);
});

it('shows a Mac its own search key from either shipped search module', function (): void {
    $root = dirname(__DIR__, 2);
    foreach (['resources/js/search-modal.js', 'resources/dist/search-modal.js'] as $module) {
        JavaScriptScenario::run($root . '/tests/Support/shortcut-hint.mjs', $root . '/' . $module);
    }
});
