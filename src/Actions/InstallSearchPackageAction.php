<?php

declare(strict_types=1);

namespace Capell\Search\Actions;

use Capell\Core\Actions\Install\PublishPackageMigrationsAction;
use Capell\Core\Actions\Install\RunMigrationsAction;
use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Search\Support\Hashing\SearchLogHashSecret;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class InstallSearchPackageAction implements PackageLifecycleAction
{
    use AsFake;
    use AsObject;

    public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
    {
        $reporter ??= new NullProgressReporter;

        PublishPackageMigrationsAction::run(new Collection([$package->name => $package]), $reporter);
        RunMigrationsAction::run($reporter);
        PublishSearchAssetsAction::run();

        try {
            SearchLogHashSecret::createWhenMissing(app()->environmentFilePath());
        } catch (Throwable $throwable) {
            // A site configured by its server has no environment file: the message says what to set, and nothing is broken.
            if (is_file(app()->environmentFilePath())) {
                report($throwable);
            }

            $reporter->error((string) __('capell-search::generic.search_log_secret_missing', ['key' => SearchLogHashSecret::ENVIRONMENT_KEY]));
        }

        $reporter->report('Capell Search installed successfully.');
    }
}
