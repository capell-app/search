<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\DiscoveryFoundation\Data\PublicUrlRegistryEntryData;
use Capell\DiscoveryFoundation\Enums\PublicUrlContentType;
use Capell\DiscoveryFoundation\Enums\PublicUrlIndexability;
use Capell\Search\Actions\FlushSiteDiscoverySearchRegistryAction;
use Capell\Search\Data\SearchResultData;
use Capell\Search\Drivers\SiteDiscoverySearch;
use Capell\Tests\Support\LaravelDefaultCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

test('site discovery search returns indexable public registry URLs', function (): void {
    $search = new SiteDiscoverySearch(new Collection([
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/services/cms-hosting',
            sourcePackage: 'capell-app/core',
            siteKey: 1,
            languageKey: 1,
            siteId: 1,
            languageId: 1,
            languageCode: 'en',
            routeName: 'capell.pages.show',
            contentType: PublicUrlContentType::Page,
        ),
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/services/private-hosting',
            sourcePackage: 'capell-app/core',
            siteKey: 1,
            languageKey: 1,
            siteId: 1,
            languageId: 1,
            indexability: PublicUrlIndexability::NoIndex,
            contentType: PublicUrlContentType::Page,
        ),
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/fr/services/cms-hosting',
            sourcePackage: 'capell-app/core',
            siteKey: 1,
            languageKey: 2,
            siteId: 1,
            languageId: 2,
            languageCode: 'fr',
            contentType: PublicUrlContentType::Page,
        ),
    ]));

    $results = $search->search('cms hosting', siteId: 1, languageId: 1);
    $firstResult = $results->items()[0] ?? null;

    expect($results->total())->toBe(1)
        ->and($firstResult)->toBeInstanceOf(SearchResultData::class)
        ->and($firstResult?->title)->toBe('Cms Hosting')
        ->and($firstResult?->url)->toBe('https://example.com/services/cms-hosting')
        ->and($firstResult?->type)->toBe('page')
        ->and($firstResult?->excerpt)->toBe('Page URL.')
        ->and($firstResult?->excerpt)->not->toContain('capell-app/core');
});

test('site discovery search matches route package and content type metadata', function (): void {
    $search = new SiteDiscoverySearch(new Collection([
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/docs/install',
            sourcePackage: 'capell-app/knowledge-base',
            siteKey: 'main',
            languageKey: 'en',
            routeName: 'knowledge-base.article',
            contentType: PublicUrlContentType::Article,
        ),
    ]));

    $results = $search->search('knowledge base article');
    $firstResult = $results->items()[0] ?? null;

    expect($results->total())->toBe(1)
        ->and($firstResult?->url)->toBe('https://example.com/docs/install')
        ->and($firstResult?->type)->toBe('article');
});

test('site discovery search translates the root url title', function (): void {
    resolve(Translator::class)->addLines([
        'generic.site_discovery_home_title' => 'Homepage',
    ], 'en', 'capell-search');

    $search = new SiteDiscoverySearch(new Collection([
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/',
            sourcePackage: 'capell-app/core',
            siteKey: 1,
            languageKey: 1,
        ),
    ]));

    $results = $search->search('homepage');
    $firstResult = $results->items()[0] ?? null;

    expect($results->total())->toBe(1)
        ->and($firstResult?->title)->toBe('Homepage');
});

test('site discovery search prefers registry titles over slug-derived titles', function (): void {
    $search = new SiteDiscoverySearch(new Collection([
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/fr/services/hebergement-cms',
            sourcePackage: 'capell-app/core',
            siteKey: 1,
            languageKey: 2,
            languageCode: 'fr',
            title: 'Hébergement CMS',
        ),
    ]));

    $results = $search->search('hébergement');
    $firstResult = $results->items()[0] ?? null;

    expect($results->total())->toBe(1)
        ->and($firstResult?->title)->toBe('Hébergement CMS');
});

test('site discovery search paginates and highlights safely', function (): void {
    $search = new SiteDiscoverySearch(new Collection([
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/services/cms-hosting',
            sourcePackage: 'capell-app/core',
            siteKey: 1,
            languageKey: 1,
        ),
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/blog/cms-launch',
            sourcePackage: 'capell-app/blog',
            siteKey: 1,
            languageKey: 1,
            contentType: PublicUrlContentType::Article,
        ),
    ]));

    $results = $search->search('cms', perPage: 1, page: 2);
    $highlighted = $search->highlight('<CMS guide>', 'CMS');

    expect($results->total())->toBe(2)
        ->and($results->items())->toHaveCount(1)
        ->and($highlighted)->toContain('<mark>CMS</mark>')
        ->and($highlighted)->toContain('&lt;')
        ->and($highlighted)->not->toContain('<CMS');
});

test('site discovery search does not match internal route names or source packages', function (): void {
    $search = new SiteDiscoverySearch(new Collection([
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/about',
            sourcePackage: 'capell-app/secretpkg',
            siteKey: 1,
            languageKey: 1,
            siteId: 1,
            languageId: 1,
            routeName: 'internal.hidden.route',
            title: 'About us',
        ),
    ]));

    expect($search->search('secretpkg', siteId: 1, languageId: 1)->total())->toBe(0)
        ->and($search->search('internal.hidden', siteId: 1, languageId: 1)->total())->toBe(0)
        ->and($search->search('about', siteId: 1, languageId: 1)->total())->toBe(1);
});

test('site discovery search reuses the cached registry within the ttl', function (): void {
    config()->set('capell-search.site_discovery.registry_cache_seconds', 60);
    Cache::put($key = 'capell-search:site-discovery-registry-entries:v' . FlushSiteDiscoverySearchRegistryAction::version() . ':1:1', [
        (new PublicUrlRegistryEntryData(canonicalUrl: 'https://example.com/cached-page', sourcePackage: 'x', siteKey: 1, languageKey: 1, siteId: 1, languageId: 1, title: 'Cached page'))->toArray(),
    ], 60);

    expect((new SiteDiscoverySearch)->search('cached', siteId: 1, languageId: 1)->total())->toBe(1);

    Cache::forget($key);
});

test('site discovery search matches page body text and shows a real excerpt', function (): void {
    $search = new SiteDiscoverySearch(new Collection([
        new PublicUrlRegistryEntryData(
            canonicalUrl: 'https://example.com/guides/setup',
            sourcePackage: 'capell-app/core',
            siteKey: 1,
            languageKey: 1,
            siteId: 1,
            languageId: 1,
            title: 'Setup guide',
            bodyText: 'Start here. Configure the quarterly invoicing schedule before you invite your team to the workspace.',
        ),
    ]));

    $result = $search->search('invoicing', siteId: 1, languageId: 1)->items()[0] ?? null;

    expect($result)->toBeInstanceOf(SearchResultData::class)
        ->and($result?->excerpt)->toContain('quarterly invoicing schedule')
        ->and($result?->excerpt)->not->toContain('URL.');
});

test('flushing the registry cache drops a page unpublished inside the ttl', function (): void {
    config()->set('capell-search.site_discovery.registry_cache_seconds', 600);
    $key = fn (): string => 'capell-search:site-discovery-registry-entries:v' . FlushSiteDiscoverySearchRegistryAction::version() . ':1:1';
    Cache::put($key(), [
        (new PublicUrlRegistryEntryData(canonicalUrl: 'https://example.com/stale-page', sourcePackage: 'x', siteKey: 1, languageKey: 1, siteId: 1, languageId: 1, title: 'Stale page'))->toArray(),
    ], 600);

    $search = new SiteDiscoverySearch;
    expect($search->search('stale', siteId: 1, languageId: 1)->total())->toBe(1);

    FlushSiteDiscoverySearchRegistryAction::run();

    // The old entry is unreachable under the new version, so the search rebuilds from the live registry.
    expect(Cache::has($key()))->toBeFalse()
        ->and($search->search('stale', siteId: 1, languageId: 1)->total())->toBe(0);
});

test('highlighting never splits an html entity', function (): void {
    $search = new SiteDiscoverySearch;

    expect($search->highlight('Tom & Jerry on amp', 'amp'))->toBe('Tom &amp; Jerry on <mark>amp</mark>');
});

test('saving a translation, url or language flushes the registry cache', function (): void {
    $before = FlushSiteDiscoverySearchRegistryAction::version();

    foreach ([Translation::class, PageUrl::class, Language::class] as $model) {
        $before = FlushSiteDiscoverySearchRegistryAction::version();
        $model::getEventDispatcher()?->dispatch('eloquent.saved: ' . $model, (new $model)->forceFill(['id' => 1]));

        expect(FlushSiteDiscoverySearchRegistryAction::version())->toBeGreaterThan($before);
    }
});

it('moves the registry version on when the cache returns it as a numeric string', function (): void {
    useSearchRegistryNumericStringCache();
    FlushSiteDiscoverySearchRegistryAction::run();
    $before = FlushSiteDiscoverySearchRegistryAction::version();

    FlushSiteDiscoverySearchRegistryAction::run();

    expect(FlushSiteDiscoverySearchRegistryAction::version())->toBeGreaterThan($before);
});

/** Makes the default cache return stored numbers as numeric strings, as the Redis store (and Valkey) does. */
function useSearchRegistryNumericStringCache(): void
{
    Cache::extend('search-numeric-strings', fn (): Repository => Cache::repository(new class extends ArrayStore
    {
        #[Override]
        public function get($key): mixed
        {
            $value = parent::get($key);

            return is_int($value) || is_float($value) ? (string) $value : $value;
        }
    }));
    config()->set('cache.stores.search-numeric-strings', ['driver' => 'search-numeric-strings']);
    config()->set('cache.default', 'search-numeric-strings');
}

test('another process repeats a site search from a file cache that keeps no objects', function (): void {
    config()->set('capell-search.site_discovery.registry_cache_seconds', 60);
    $directory = sys_get_temp_dir() . '/capell-search-' . Str::random(12);
    LaravelDefaultCache::useFiles($directory);

    try {
        $language = Language::factory()->create();
        $site = Site::factory()->language($language)->withTranslations($language)->create();
        Page::factory()->site($site)->published()->withTranslations($language, ['title' => 'Pruning roses'])->create();
        $search = static fn (): array => (new SiteDiscoverySearch)->search('pruning', siteId: $site->id, languageId: $language->id)->items();

        $first = $search();
        LaravelDefaultCache::startAnotherProcess();

        expect($first)->toHaveCount(1)
            ->and($search())->toEqual($first);
    } finally {
        File::deleteDirectory($directory);
    }
});
