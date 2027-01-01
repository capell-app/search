<?php

declare(strict_types=1);

namespace Capell\Search\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A model of a site's own, held by Scout. Its language comes from a column, only from what it hands to the search service, or from nowhere. */
final class SearchScoutTableModel extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    public const string TABLE = 'search_scout_records';

    public static bool $handsOverLanguage = false;

    public $timestamps = false;

    protected $table = self::TABLE;

    protected $guarded = [];

    public static function search(string $query): SearchScoutTableBuilder
    {
        return new SearchScoutTableBuilder($query);
    }

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        $values = $this->getAttributes();

        return [
            'title' => $values['title'],
            'slug' => $values['slug'],
            'is_public' => true,
            ...(self::$handsOverLanguage ? ['language_id' => $values['language_id'] ?? $values['tongue'] ?? null] : []),
        ];
    }
}
