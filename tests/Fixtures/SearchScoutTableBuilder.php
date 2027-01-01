<?php

declare(strict_types=1);

namespace Capell\Search\Tests\Fixtures;

use Illuminate\Pagination\LengthAwarePaginator;

/** Filters as Scout does: with the collection and database engines in the table, with a search service in what was handed over. */
final class SearchScoutTableBuilder
{
    /** @var array<string, mixed> */
    private array $wheres = [];

    public function __construct(private readonly string $query) {}

    public function where(string $field, mixed $value): self
    {
        $this->wheres[$field] = $value;

        return $this;
    }

    /** @return LengthAwarePaginator<int, SearchScoutTableModel> */
    public function paginate(int $perPage, int $page): LengthAwarePaginator
    {
        $records = SearchScoutTableModel::query()->where('title', 'like', '%' . $this->query . '%');

        if (in_array(config('scout.driver'), ['collection', 'database'], true)) {
            $found = $records->where($this->wheres)->get();
        } else {
            $found = $records->get()->filter(fn (SearchScoutTableModel $record): bool => array_all(
                $this->wheres,
                static fn (mixed $value, string $field): bool => ($record->toSearchableArray()[$field] ?? null) === $value,
            ));
        }

        return new LengthAwarePaginator($found->forPage($page, $perPage)->values()->all(), $found->count(), $perPage, $page);
    }
}
