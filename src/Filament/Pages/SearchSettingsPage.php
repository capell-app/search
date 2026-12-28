<?php

declare(strict_types=1);

namespace Capell\Search\Filament\Pages;

use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Filament\Pages\AbstractPackageSettingsPage;

final class SearchSettingsPage extends AbstractPackageSettingsPage
{
    use HasCapellPageShield;

    protected static string $settingsGroup = 'search';

    protected static ?string $slug = 'extensions/search/settings';
}
