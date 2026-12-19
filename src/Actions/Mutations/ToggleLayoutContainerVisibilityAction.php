<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\Mutations;

use Capell\LayoutBuilder\Data\LayoutBuilderStateData;
use Capell\LayoutBuilder\Data\LayoutChangeData;
use Capell\LayoutBuilder\Data\LayoutMutationResultData;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Hides a container from visitors, or shows it again. The container, its widgets
 * and its settings stay in the layout either way.
 *
 * @method static LayoutMutationResultData run(LayoutBuilderStateData $state, string $containerKey)
 */
final class ToggleLayoutContainerVisibilityAction
{
    use AsFake;
    use AsObject;

    public function handle(LayoutBuilderStateData $state, string $containerKey): LayoutMutationResultData
    {
        if (! isset($state->containers[$containerKey])) {
            return new LayoutMutationResultData($state);
        }

        $containers = $state->containers;
        $hide = ! LayoutContainerVisibility::isHidden($containers[$containerKey]);
        $meta = $state->containerMeta($containerKey);

        if ($hide) {
            $meta[LayoutContainerVisibility::META_KEY] = true;
        } else {
            unset($meta[LayoutContainerVisibility::META_KEY]);
        }

        $containers[$containerKey] = [...$state->container($containerKey), 'meta' => $meta];

        return NormalizeLayoutBuilderStateAction::run(new LayoutBuilderStateData(
            containers: $containers,
            assets: $state->assets,
            originalAssets: $state->originalAssets,
            selectedRecords: $state->selectedRecords,
        ))->withChanges([
            new LayoutChangeData(
                type: $hide ? 'container_hidden' : 'container_shown',
                label: $hide
                    ? __('capell-layout-builder::message.container_hidden', ['container' => $containerKey])
                    : __('capell-layout-builder::message.container_shown', ['container' => $containerKey]),
                containerKey: $containerKey,
                widgetIndex: null,
            ),
        ]);
    }
}
