<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\Mutations;

use Capell\LayoutBuilder\Data\LayoutBuilderStateData;
use Capell\LayoutBuilder\Data\LayoutChangeData;
use Capell\LayoutBuilder\Data\LayoutMutationResultData;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Hides one placed widget from visitors, or shows it again. The widget, its place
 * and its settings stay in the layout either way.
 *
 * @method static LayoutMutationResultData run(LayoutBuilderStateData $state, string $containerKey, int $widgetIndex)
 */
final class ToggleLayoutWidgetVisibilityAction
{
    use AsFake;
    use AsObject;

    public function handle(LayoutBuilderStateData $state, string $containerKey, int $widgetIndex): LayoutMutationResultData
    {
        $containers = $state->containers;
        $container = is_array($containers[$containerKey] ?? null) ? $containers[$containerKey] : [];
        $widgets = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
        $widget = LayoutWidgetData::normalize($widgets[$widgetIndex] ?? null);

        if ($widget === []) {
            return new LayoutMutationResultData($state);
        }

        $hide = ! LayoutContainerVisibility::isHidden($widget);
        $meta = is_array($widget['meta'] ?? null) ? $widget['meta'] : [];
        unset($meta[LayoutContainerVisibility::META_KEY]);

        if ($hide) {
            $meta[LayoutContainerVisibility::META_KEY] = true;
        }

        $widgets[$widgetIndex] = [...$widget, 'meta' => $meta];
        $containers[$containerKey] = [...$container, 'widgets' => $widgets];
        $name = (string) LayoutWidgetData::key($widget);

        return NormalizeLayoutBuilderStateAction::run(new LayoutBuilderStateData(
            containers: $containers,
            assets: $state->assets,
            originalAssets: $state->originalAssets,
            selectedRecords: $state->selectedRecords,
        ))->withChanges([
            new LayoutChangeData(
                type: $hide ? 'widget_hidden' : 'widget_shown',
                label: $hide
                    ? __('capell-layout-builder::message.widget_hidden', ['widget' => $name])
                    : __('capell-layout-builder::message.widget_shown', ['widget' => $name]),
                containerKey: $containerKey,
                widgetIndex: $widgetIndex,
            ),
        ]);
    }
}
