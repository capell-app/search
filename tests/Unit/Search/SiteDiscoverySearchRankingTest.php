<?php

declare(strict_types=1);

use Capell\DiscoveryFoundation\Data\PublicUrlRegistryEntryData;
use Capell\Search\Data\SearchResultData;
use Capell\Search\Drivers\SiteDiscoverySearch;
use Illuminate\Support\Collection;

function searchRankingPage(string $url, string $title, string $text): PublicUrlRegistryEntryData
{
    return new PublicUrlRegistryEntryData(
        canonicalUrl: $url,
        sourcePackage: 'capell-app/core',
        siteKey: 1,
        languageKey: 1,
        siteId: 1,
        languageId: 1,
        languageCode: 'en',
        title: $title,
        bodyText: $text,
    );
}

/**
 * @param  list<PublicUrlRegistryEntryData>  $pages
 * @return list<string>
 */
function searchRankingTitles(array $pages, string $query): array
{
    return array_values(array_map(
        static fn (SearchResultData $result): string => $result->title,
        new SiteDiscoverySearch(new Collection($pages))->search($query, siteId: 1, languageId: 1)->items(),
    ));
}

test('the page named after the words comes before pages that mention them more often', function (): void {
    $pages = array_map(static fn (int $number): PublicUrlRegistryEntryData => searchRankingPage(
        'https://example.com/news/' . $number,
        'News ' . $number,
        'Our opening hours change in winter. Look up the opening hours before you come.',
    ), range(1, 12));
    $pages[] = searchRankingPage('https://example.com/visit', 'Opening hours', 'Monday to Friday, nine to five.');

    expect(searchRankingTitles($pages, 'opening hours')[0] ?? null)->toBe('Opening hours');
});

test('a word of the domain finds the pages about it, not every page of the site', function (): void {
    expect(searchRankingTitles([
        searchRankingPage('https://harbour-bakery.example/bread', 'Our bread', 'Baked each morning in the bakery.'),
        searchRankingPage('https://harbour-bakery.example/parking', 'Parking', 'Leave the car behind the church.'),
    ], 'bakery'))->toBe(['Our bread']);
});
