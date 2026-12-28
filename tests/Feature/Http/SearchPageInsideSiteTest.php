<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Search\Tests\Support\PublishedSearchTarget;

function searchPageSite(string $host, Language $language, string $name): Site
{
    $theme = Theme::query()->where('key', 'default')->first() ?? Theme::factory()->default()->create();
    $site = Site::factory()->theme($theme)->create(['name' => $name, 'language_id' => $language->id]);
    $site->translations()->create(['language_id' => $language->id, 'title' => $name]);
    SiteDomain::factory()->site($site)->language($language)->create([
        'domain' => $host, 'scheme' => 'http', 'path' => null, 'default' => true, 'status' => true,
    ]);

    return $site;
}

beforeEach(function (): void {
    Blueprint::factory()->page()->default()->create();
    Layout::query()->where('key', 'default')->exists() || Layout::factory()->default()->create();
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
        ->assertContainsElement('body main button[style="color: var(--color-primary-on, #ffffff)"]')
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
