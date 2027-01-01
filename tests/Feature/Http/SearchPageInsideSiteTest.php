<?php

declare(strict_types=1);

use Capell\Core\Contracts\SiteAccessPolicyProvider;
use Capell\Core\Data\SiteAccessContextData;
use Capell\Core\Data\SiteAccessPolicyData;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\SiteAccess\SiteAccessPolicyRegistry;
use Capell\FoundationTheme\Support\SearchSwitch;
use Capell\FoundationTheme\Support\Themes\ThemeChrome;
use Capell\Search\Tests\Support\PublishedSearchTarget;
use Capell\Tests\Support\RenderedHtml;

function searchPageSite(string $host, Language $language, string $name, ?string $path = null): Site
{
    $theme = Theme::query()->where('key', 'default')->first() ?? Theme::factory()->default()->create();
    $site = Site::factory()->theme($theme)->create(['name' => $name, 'language_id' => $language->id]);
    $site->translations()->create(['language_id' => $language->id, 'title' => $name]);
    SiteDomain::factory()->site($site)->language($language)->create([
        'domain' => $host, 'scheme' => 'http', 'path' => $path, 'default' => true, 'status' => true,
    ]);

    return $site;
}

beforeEach(function (): void {
    Blueprint::factory()->page()->default()->create();
    if (! Layout::query()->where('key', 'default')->exists()) {
        Layout::factory()->default()->create();
    }
});

it('answers the search address inside the header, styles and footer of the site it was asked on', function (string $address): void {
    searchPageSite('first.example', Language::factory()->english()->create(), 'First Site');
    searchPageSite('second.example', Language::factory()->create(['code' => 'de', 'locale' => 'de', 'name' => 'Deutsch']), 'Zweite Seite');

    $english = $this->get('http://first.example' . $address)->assertOk();
    $german = $this->get('http://second.example' . $address)->assertOk();

    $english->assertSee('<!DOCTYPE html>', false)
        ->assertSee('First Site')
        ->assertDontSee('Zweite Seite')
        ->assertContainsElement('html', ['lang' => 'en'])
        ->assertContainsElement('head link[rel="stylesheet"]')
        ->assertContainsElement('body header')
        ->assertContainsElement('body main section.search-page h1', ['text' => 'Search'])
        ->assertContainsElement('body main button[style*="background-color"]')
        ->assertContainsElement('body footer');
    expect((string) $english->getContent())->toMatch('/<title>\s*Search\b[^<]*First Site\s*<\/title>/');

    $german->assertSee('Zweite Seite')
        ->assertSee(trans('capell-search::generic.page_title', [], 'de'))
        ->assertDontSee('First Site')
        ->assertContainsElement('html', ['lang' => 'de']);

    foreach ([$english, $german] as $response) {
        $response->assertHeader('X-Robots-Tag', 'noindex, follow')
            ->assertDontSee('data-capell-editor', false);
        expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    }

    // The next request of the same process starts in the application's own language.
    expect(app()->getLocale())->toBe('en');
})->with(['/search', '/search?q=mugs']);

it('still answers beside a Theme Foundation that is older than itself', function (): void {
    // A site can take the new Search first. Up to 1.0.66 Foundation has this class, but names no look for the header.
    app()->instance(ThemeChrome::class, new class {});
    searchPageSite('first.example', Language::factory()->english()->create(), 'First Site');

    $this->get('http://first.example/search?q=mugs')->assertOk()
        ->assertSee('First Site')
        ->assertContainsElement('body header')
        ->assertContainsElement('body footer');
});

it('still answers on a site that has no layout at all', function (): void {
    searchPageSite('first.example', Language::factory()->english()->create(), 'First Site');
    Layout::query()->delete();

    $this->get('http://first.example/search?q=mugs')
        ->assertOk()
        ->assertSee('mugs')
        ->assertHeader('X-Robots-Tag', 'noindex, follow');
});

it('leaves an ordinary page working in a language that Core has no text for', function (): void {
    searchPageSite('second.example', Language::factory()->create(['code' => 'de', 'locale' => 'de', 'name' => 'Deutsch']), 'Zweite Seite');
    PublishedSearchTarget::at('/kontakt', 'second.example');

    $this->get('http://second.example/kontakt')->assertOk()->assertSee('Published /kontakt');
});

it('answers a visitor who types a word that Capell keeps out of its own pages', function (string $address): void {
    searchPageSite('first.example', Language::factory()->english()->create(), 'First Site');

    // The word is still on the page the visitor gets: only the copy that is inspected leaves it out.
    $this->get('http://first.example' . $address)->assertOk()->assertSee('previewSignature');
})->with([
    'alone in the box' => '/search?q=previewSignature',
    'beside other words' => '/search?q=mugs+previewSignature',
]);

it('keeps a visitor on the site they search from when sites share a domain', function (): void {
    $language = Language::factory()->english()->create();
    searchPageSite('shared.example', $language, 'First Site');
    searchPageSite('shared.example', $language, 'Shop Site', '/shop');
    PublishedSearchTarget::at('/mugs', 'shared.example');

    foreach (['/shop' => 'Shop Site', '' => 'First Site'] as $path => $name) {
        $html = (string) $this->get("http://shared.example{$path}/search?q=mugs")->assertOk()
            ->assertSee($name)->assertDontSee($name === 'Shop Site' ? 'First Site' : 'Shop Site')
            ->assertHeader('X-Robots-Tag', 'noindex, follow')->getContent();
        $page = new RenderedHtml($html);

        // Without scripts the form is what a visitor has, with them the addresses that the search box reads.
        expect($page->element('//form[@role="search"]')->getAttribute('action'))->toBe("{$path}/search")
            ->and($page->element('//*[@data-site-search-click-url]')->getAttribute('data-site-search-click-url'))->toBe($path === '' ? '/search/click' : '/search/click?site_path=' . urlencode($path));
        // A search box that was saved in the content of a page follows the site it is shown on.
        expect(resolve(SearchSwitch::class)->onThisSite('/search'))->toBe("{$path}/search")
            ->and(resolve(SearchSwitch::class)->onThisSite('https://elsewhere.example/search'))->toBe('https://elsewhere.example/search');
        $this->getJson("http://shared.example{$path}/search/autocomplete?q=mugs")->assertOk()
            ->assertJsonPath('allResultsUrl', "{$path}/search?q=mugs");
    }
});

it('searches only the pages of the site that stands below the path', function (): void {
    $language = Language::factory()->english()->create();
    searchPageSite('shared.example', $language, 'First Site');
    searchPageSite('shared.example', $language, 'Shop Site', '/shop');
    PublishedSearchTarget::at('/mugs', 'shared.example');

    expect($this->getJson('http://shared.example/search/autocomplete?q=Published')->assertOk()->json('results'))->not->toBe([])
        ->and($this->getJson('http://shared.example/shop/search/autocomplete?q=Published')->assertOk()->json('results'))->toBe([]);
});

it('leaves an address that only looks like the search of a site to the page that has it', function (): void {
    searchPageSite('shared.example', Language::factory()->english()->create(), 'First Site');
    PublishedSearchTarget::at('/guides/search', 'shared.example');

    $this->get('http://shared.example/guides/search')->assertOk()->assertSee('Published /guides/search');
    $this->get('http://shared.example/nothing/search?q=mugs')->assertNotFound();
});

it('refuses the search below a path where the site is off, protected or has search switched off', function (string $reason): void {
    $language = Language::factory()->english()->create();
    searchPageSite('shared.example', $language, 'First Site');
    $site = searchPageSite('shared.example', $language, 'Shop Site', '/shop');

    match ($reason) {
        'site off' => $site->update(['status' => false]),
        'search off' => config()->set('capell-search.enabled', false),
        default => resolve(SiteAccessPolicyRegistry::class)->register(new class implements SiteAccessPolicyProvider
        {
            #[Override]
            public function key(): string
            {
                return 'shop-only';
            }

            #[Override]
            public function resolve(SiteAccessContextData $context): ?SiteAccessPolicyData
            {
                return $context->site?->name === 'Shop Site' ? new SiteAccessPolicyData(active: true) : null;
            }
        }),
    };

    $this->get('http://shared.example/shop/search?q=mugs')->assertNotFound()->assertDontSee('Shop Site');
    $this->getJson('http://shared.example/shop/search/autocomplete?q=mugs')->assertNotFound();
    $this->postJson('http://shared.example/search/click?site_path=/shop', ['query' => 'mugs', 'url' => '/shop/mugs'])->assertNotFound();
})->with(['site off', 'protected', 'search off']);
