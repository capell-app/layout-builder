<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\Layout;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * On MySQL a package's sidebar was added to a starter layout while its main area stayed as wide as the page, so the
 * sidebar fell below it. Makes room for that sidebar, only where the main area is still exactly the starter's.
 *
 * @method static int run()
 */
final class RepairStarterMainAreasAction
{
    use AsFake;
    use AsObject;

    /** @return int how many layouts were changed, so a second run returns 0 */
    public function handle(): int
    {
        $contributions = resolve(ApplyLayoutSidebarWidgetContributionsAction::class);

        // Drafts too: publishing one would bring the fault back.
        return Layout::query()->withoutGlobalScopes()
            ->whereIn('key', [LayoutEnum::Default->value, LayoutEnum::Results->value])
            ->orderBy('id')
            ->get()
            ->filter(static function (Layout $layout) use ($contributions): bool {
                // A layout that cannot be saved, for example because it names a view that is gone, must not stop an update.
                return (bool) rescue(static fn (): bool => $contributions->makeRoomForSidebar($layout), false);
            })
            ->count();
    }
}
