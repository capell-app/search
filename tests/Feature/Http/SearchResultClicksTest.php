<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Search\Models\SearchLog;
use Capell\Search\Tests\Support\PublishedSearchTarget;
use Dom\HTMLDocument;

it('records which result a visitor opened from the results page', function (): void {
    Blueprint::factory()->page()->default()->create();
    if (! Layout::query()->where('key', 'default')->exists()) {
        Layout::factory()->default()->create();
    }
    $language = Language::factory()->english()->create();
    $theme = Theme::query()->where('key', 'default')->first() ?? Theme::factory()->default()->create();
    $site = Site::factory()->theme($theme)->create(['name' => 'First Site', 'language_id' => $language->id]);
    $site->translations()->create(['language_id' => $language->id, 'title' => 'First Site']);
    SiteDomain::factory()->site($site)->language($language)->create([
        'domain' => 'first.example', 'scheme' => 'http', 'path' => null, 'default' => true, 'status' => true,
    ]);
    PublishedSearchTarget::at('/mugs', 'first.example');

    $page = $this->get('http://first.example/search?q=mugs')->assertOk();
    $link = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR)->querySelector('a[data-site-search-click]');

    // What the browser sends when the visitor opens that result.
    $this->post('http://first.example/search/click', [
        'query' => $link?->getAttribute('data-site-search-query'),
        'url' => $link?->getAttribute('href'),
        'token' => $link?->getAttribute('data-site-search-token'),
    ])->assertNoContent();

    // One application answers both requests here, so the first search is written again after the second.
    expect(SearchLog::query()->get()->pluck('clicked_result_url')->filter()->values()->all())->toBe(['/mugs']);
});
