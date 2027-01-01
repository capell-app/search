<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\DiscoveryFoundation\Data\PublicUrlRegistryEntryData;
use Capell\Search\Actions\RunAutocompleteSearchAction;
use Capell\Search\Contracts\Search;
use Capell\Search\Data\AutocompleteSearchResultData;
use Capell\Search\Drivers\SiteDiscoverySearch;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

test('the search box finds a page by the synonym an owner added, after the pages that hold the typed word', function (): void {
    config()->set('capell-search.synonyms', ['tee' => ['t-shirt']]);

    $page = static fn (string $path, string $title): PublicUrlRegistryEntryData => new PublicUrlRegistryEntryData(
        canonicalUrl: 'https://example.com/' . $path,
        sourcePackage: 'capell-app/core',
        siteKey: 1,
        languageKey: 1,
        siteId: 1,
        languageId: 1,
        title: $title,
    );
    app()->instance(Search::class, new SiteDiscoverySearch(new Collection([
        $page('clothes/t-shirts', 'T-shirts'),
        $page('golf', 'Tee times'),
        $page('contact', 'Contact'),
    ])));

    $site = new Site;
    $site->setRawAttributes(['id' => 1, 'name' => 'Capell']);

    $request = Request::create('/search/autocomplete', 'GET', ['q' => 'tee']);
    $request->attributes->set('site', $site);

    $titles = array_map(
        static fn (AutocompleteSearchResultData $result): string => $result->title,
        RunAutocompleteSearchAction::run($request)->results,
    );

    expect($titles)->toBe(['Tee times', 'T-shirts']);
});
