<?php

declare(strict_types=1);

namespace Capell\Search\Upgrade;

use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\Search\Actions\EncryptLegacySearchLogPiiAction;
use Capell\Search\Actions\RehashSearchLogsAction;
use Capell\Search\Support\Hashing\SearchLogHashSecret;
use Illuminate\Support\Facades\Schema;
use Override;
use Throwable;

/**
 * Gives a site that already has Search the secret a new installation gets, so its searches are recorded too.
 * It is a task, not a step: a site whose environment file cannot be written is told so on every upgrade until
 * somebody has set the secret, and a missing secret never stops the upgrade.
 */
final class CreateSearchLogSecretUpgradeTask implements UpgradeTaskContract
{
    /** The container tag Core's upgrade runner collects tasks from; Core owns the name and reads it as a literal. */
    public const string TAG = 'capell.upgrade-tasks';

    #[Override]
    public function label(): string
    {
        return (string) __('capell-search::generic.upgrade_search_log_secret');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        if ($context->dryRun || SearchLogHashSecret::configured()) {
            return true;
        }

        try {
            SearchLogHashSecret::createWhenMissing(app()->environmentFilePath());
        } catch (Throwable $throwable) {
            report($throwable);
            $context->addNote((string) __('capell-search::generic.search_log_secret_missing', ['key' => SearchLogHashSecret::ENVIRONMENT_KEY]));

            return true;
        }

        $this->bringOlderRowsUpToDate();
        $context->addNote((string) __('capell-search::generic.search_log_secret_created'));

        if (app()->configurationIsCached()) {
            $context->addNote((string) __('capell-search::generic.search_log_secret_config_cached'));
        }

        return true;
    }

    /** The steps that encrypt and re-key older rows ran before this task, when there was no secret to do it with. */
    private function bringOlderRowsUpToDate(): void
    {
        $table = EncryptLegacySearchLogPiiAction::table();

        if (! Schema::hasTable($table) || ! Schema::hasColumns($table, ['normalized_query_hash', 'clicked_result_hash'])) {
            return;
        }

        if (EncryptLegacySearchLogPiiAction::make()->hasLegacyRows()) {
            EncryptLegacySearchLogPiiAction::run();
        }

        if (RehashSearchLogsAction::make()->hasStaleRows()) {
            RehashSearchLogsAction::run();
        }
    }
}
