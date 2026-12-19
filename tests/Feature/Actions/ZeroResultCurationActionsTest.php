<?php

declare(strict_types=1);

use Capell\Search\Actions\CreatePromotedResultFromZeroResultSearchAction;
use Capell\Search\Actions\CreateSynonymFromZeroResultSearchAction;
use Capell\Search\Actions\ResolveExpandedSearchQueriesAction;
use Capell\Search\Actions\ResolvePromotedSearchResultsAction;
use Capell\Search\Enums\SearchDriver;
use Capell\Search\Settings\SearchSettings;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(UsesIsolatedMigrationDatabase::class);

beforeEach(function (): void {
    seedSearchSetting('enabled', true);
    seedSearchSetting('show_header_search', true);
    seedSearchSetting('results_per_page', 10);
    seedSearchSetting('driver', SearchDriver::SiteDiscovery->value);
    seedSearchSetting('record_search_logs', true);
    seedSearchSetting('log_retention_days', 180);
    seedSearchSetting('hash_visitor_data', true);
    seedSearchSetting('minimum_query_length', 2);
    seedSearchSetting('sources', []);
    seedSearchSetting('synonyms', [
        'cms' => ['content management system'],
    ]);
    seedSearchSetting('typo_corrections', []);
    seedSearchSetting('typo_terms', []);
    seedSearchSetting('typo_max_distance', 1);
    seedSearchSetting('promoted_results', [
        [
            'queries' => ['pricing'],
            'title' => 'Pricing',
            'url' => '/pricing',
            'excerpt' => 'Plan information.',
            'type' => 'page',
            'score' => 1000.0,
        ],
    ]);

    app()->forgetInstance(SearchSettings::class);
});

test('creates a synonym from a zero-result query', function (): void {
    $synonyms = CreateSynonymFromZeroResultSearchAction::run('Capel CMS', 'Capell CMS');

    expect($synonyms)->toHaveKey('capell cms')
        ->and($synonyms['capell cms'])->toBe(['capel cms'])
        ->and(ResolveExpandedSearchQueriesAction::run('capel cms'))->toContain('capell cms');
});

test('does not duplicate zero-result synonym aliases', function (): void {
    CreateSynonymFromZeroResultSearchAction::run('Capel CMS', 'Capell CMS');
    $synonyms = CreateSynonymFromZeroResultSearchAction::run('capel cms', 'capell cms');

    expect($synonyms['capell cms'])->toBe(['capel cms']);
});

test('creates a promoted result from a zero-result query', function (): void {
    $promotions = CreatePromotedResultFromZeroResultSearchAction::run(
        zeroResultQuery: 'Implementation help',
        title: 'Implementation services',
        url: '/services/implementation',
        excerpt: 'Talk to the implementation team.',
        type: 'service',
        score: 1200.0,
    );

    expect($promotions)->toHaveCount(2)
        ->and($promotions[1])->toMatchArray([
            'queries' => ['implementation help'],
            'title' => 'Implementation services',
            'url' => '/services/implementation',
            'excerpt' => 'Talk to the implementation team.',
            'type' => 'service',
            'score' => 1200.0,
        ])
        ->and(ResolvePromotedSearchResultsAction::run('implementation help'))->toHaveCount(1)
        ->and(ResolvePromotedSearchResultsAction::run('implementation help')[0]->title)->toBe('Implementation services');
});

test('zero-result promotion creation rejects destinations excluded by public search', function (string $url): void {
    $before = resolve(SearchSettings::class)->promoted_results;
    expect(fn () => CreatePromotedResultFromZeroResultSearchAction::run('Private destination', 'Result', $url))
        ->toThrow(ValidationException::class)
        ->and(resolve(SearchSettings::class)->promoted_results)->toBe($before);
})->with(['/admin/users', 'javascript:alert(1)']);

test('replaces duplicate promoted results for the same zero-result query and url', function (): void {
    CreatePromotedResultFromZeroResultSearchAction::run('Implementation help', 'Old title', '/services/implementation');
    $promotions = CreatePromotedResultFromZeroResultSearchAction::run('implementation help', 'New title', '/services/implementation');

    expect($promotions)->toHaveCount(2)
        ->and($promotions[1]['title'])->toBe('New title');
});

test('zero-result curation reports persistence failures to the caller', function (bool $synonym): void {
    // Simulate unavailable persistence at the database boundary, leaving the Action real.
    DB::statement(DB::connection()->getDriverName() === 'sqlite'
        ? 'CREATE TRIGGER reject_curation BEFORE UPDATE ON settings BEGIN SELECT RAISE(ABORT, \'curation storage unavailable\'); END'
        : 'CREATE TRIGGER reject_curation BEFORE UPDATE ON settings FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'curation storage unavailable\'');
    try {
        expect(function () use ($synonym): void {
            if ($synonym) {
                CreateSynonymFromZeroResultSearchAction::run('misspelled topic', 'correct topic');
            } else {
                CreatePromotedResultFromZeroResultSearchAction::run('missing topic', 'Curated topic', '/curated-topic');
            }
        })->toThrow(QueryException::class, 'curation storage unavailable');
    } finally {
        DB::statement('DROP TRIGGER reject_curation');
    }
})->with(['synonym curation' => true, 'promoted-result curation' => false]);

function seedSearchSetting(string $name, mixed $payload): void
{
    DB::table('settings')->updateOrInsert([
        'group' => SearchSettings::group(),
        'name' => $name,
    ], [
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'locked' => false,
    ]);
}
