<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class CountLinkedLayoutPresetUsagesAction
{
    use AsFake;
    use AsObject;

    /**
     * Counts only what the signed-in admin may see: a preset on another site counts as unused, and layouts on other
     * sites are left out, so the count never reveals how another site uses a preset.
     */
    public function handle(LayoutPreset $preset, ?Layout $excludingLayout = null): int
    {
        if (! SiteScope::applyForCurrentActor(LayoutPreset::query())->whereKey($preset->getKey())->exists()) {
            return 0;
        }

        $visibleLayouts = Layout::query();
        $visibleLayoutKey = $visibleLayouts->getModel()->getQualifiedKeyName();
        $excludingLayoutKey = $excludingLayout?->getKey();

        return LayoutPresetUsage::query()
            ->where('preset_id', $preset->getKey())
            ->whereIn('layout_id', SiteScope::applyForCurrentActor($visibleLayouts)->select($visibleLayoutKey))
            ->when(
                $excludingLayout instanceof Layout,
                static fn (Builder $query): Builder => $query->where('layout_id', '!=', $excludingLayoutKey),
            )
            ->count();
    }
}
