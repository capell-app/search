<?php

declare(strict_types=1);

use Capell\Search\Data\SearchableSourceData;
use Capell\Search\Data\SearchResultData;
use Capell\Search\Drivers\ScoutSearch;
use Capell\Search\Support\SearchableSourceRegistry;
use Capell\Search\Tests\Fixtures\SearchScoutTableModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @param  list<array<string, mixed>>  $records
 * @return list<string>
 */
function scoutSourceLanguageAddresses(array $records, int $languageId): array
{
    foreach ($records as $record) {
        SearchScoutTableModel::query()->create($record);
    }

    $registry = new SearchableSourceRegistry;
    $registry->register(new SearchableSourceData(key: 'own', label: 'Own', modelClass: SearchScoutTableModel::class, type: 'own', siteScoped: false));

    return array_values(array_map(
        static fn (SearchResultData $result): string => $result->url,
        new ScoutSearch($registry)->search('Laravel', languageId: $languageId)->items(),
    ));
}

function scoutSourceLanguageTable(?string $languageColumn): void
{
    Schema::create(SearchScoutTableModel::TABLE, static function (Blueprint $table) use ($languageColumn): void {
        $table->id();
        $table->string('title');
        $table->string('slug');

        if ($languageColumn !== null) {
            $table->unsignedBigInteger($languageColumn)->nullable();
        }
    });
}

afterEach(function (): void {
    SearchScoutTableModel::$handsOverLanguage = false;
    Schema::dropIfExists(SearchScoutTableModel::TABLE);
});

it('finds the records of a source that has no language in every language', function (string $driver): void {
    config()->set('scout.driver', $driver);
    scoutSourceLanguageTable(null);

    expect(scoutSourceLanguageAddresses([['title' => 'Laravel kit', 'slug' => 'kit']], languageId: 7))->toBe(['/kit']);
})->with(['collection', 'database', 'typesense']);

it('finds the records of a source whose table has a language that the search service was never given', function (): void {
    config()->set('scout.driver', 'typesense');
    scoutSourceLanguageTable('language_id');

    expect(scoutSourceLanguageAddresses([['title' => 'Laravel kit', 'slug' => 'kit', 'language_id' => 8]], languageId: 7))->toBe(['/kit']);
});

it('keeps to the language of the visitor in a source that has one', function (string $driver, string $column): void {
    config()->set('scout.driver', $driver);
    SearchScoutTableModel::$handsOverLanguage = true;
    scoutSourceLanguageTable($column);

    expect(scoutSourceLanguageAddresses([
        ['title' => 'Laravel for all', 'slug' => 'all', $column => null],
        ['title' => 'Laravel kit', 'slug' => 'kit', $column => 7],
        ['title' => 'Laravel Baukasten', 'slug' => 'baukasten', $column => 8],
    ], languageId: 7))->toBe(['/kit']);
})->with([
    'in the table' => ['collection', 'language_id'],
    'in the table and the search service' => ['typesense', 'language_id'],
    'only in the search service' => ['typesense', 'tongue'],
]);
