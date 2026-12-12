<?php

declare(strict_types=1);

namespace Capell\Search\Filament\Widgets;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Search\Actions\BuildTopSearchesQueryAction;
use Capell\Search\Data\SearchTermSummaryData;
use Capell\Search\Filament\Widgets\Concerns\BuildsSearchInsightsWindow;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Support\Collection;
use Override;

final class TopSearchesFilamentWidget extends BaseWidget implements CapellFilamentWidgetContract
{
    use BuildsSearchInsightsWindow;
    use GatedByRoleAndSettings;

    /** @var list<string> */
    protected static array $rolesConfigKeys = ['administrator', 'super_admin'];

    protected static string $settingsKey = 'top_searches';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = ['md' => 1];

    protected static ?int $sort = 2;

    #[Override]
    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): Collection => $this->getRecords())
            ->queryStringIdentifier('search-top-searches')
            ->paginated(false)
            ->searchable(false)
            ->heading(__('capell-search::dashboard.top_searches'))
            ->columns([
                TextColumn::make('query')
                    ->label(__('capell-search::dashboard.query')),
                TextColumn::make('searches')
                    ->label(__('capell-search::dashboard.searches'))
                    ->numeric(),
                TextColumn::make('resultsCount')
                    ->label(__('capell-search::dashboard.results'))
                    ->numeric(),
            ]);
    }

    /**
     * @return Collection<int, array{id: string, query: string, searches: int, resultsCount: int}>
     */
    private function getRecords(): Collection
    {
        return BuildTopSearchesQueryAction::run($this->getInsightsWindow(), 5)
            ->map(fn (SearchTermSummaryData $summary, int $index): array => [
                'id' => 'top-search-' . $index,
                'query' => $summary->query,
                'searches' => $summary->searches,
                'resultsCount' => $summary->resultsCount,
            ]);
    }
}
