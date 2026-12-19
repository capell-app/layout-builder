<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Hero\Actions\InstallHeroLayoutDefaultsAction;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SetupLayoutBuilderPackageAction implements PackageLifecycleAction
{
    use AsFake;
    use AsObject;

    public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
    {
        $reporter ??= new NullProgressReporter;

        $force = (bool) ($arguments['force'] ?? false);
        // Read before installation: its layout setup empties the Home layout's containers.
        $homeContainers = $this->homeLayout()?->containers;

        InstallPackageAction::run();

        if ($force || $this->isSeededDefault($homeContainers)) {
            InstallHeroLayoutDefaultsAction::run($force);
        } else {
            $this->homeLayout()?->update(['containers' => $homeContainers]);
        }

        $reporter->report('Capell Layout Builder setup completed successfully.');
    }

    private function homeLayout(): ?Layout
    {
        return Layout::query()->where('key', LayoutEnum::Home->value)->first();
    }

    /**
     * Setup is rerun on existing sites, where an edited Home layout belongs to the editor.
     *
     * @param  array<array-key, mixed>|null  $containers
     */
    private function isSeededDefault(?array $containers): bool
    {
        if ($containers === null || $containers === []) {
            return true;
        }

        return array_keys($containers) === ['main']
            && data_get($containers, 'main.widgets') === [['widget_key' => 'page-content']];
    }
}
