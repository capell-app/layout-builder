<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\LayoutBuilder\Data\LayoutBuilderTreeContainerData;
use Capell\LayoutBuilder\Data\LayoutBuilderTreeData;
use Capell\LayoutBuilder\Data\LayoutBuilderTreeWidgetData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildLayoutBuilderTreeAction
{
    use AsFake;
    use AsObject;

    /** Areas a layout repeats on every page that uses it. */
    private const array SITE_WIDE_AREAS = ['header', 'footer'];

    /**
     * @param  array<string, array<string, mixed>>  $containers
     * @param  array<string, array<int, Widget>>  $containerWidgets
     * @param  array<string, array<int, array<int, array<string, mixed>>>>  $assets
     */
    public function handle(
        array $containers,
        array $containerWidgets,
        array $assets,
        ?Pageable $page,
        ?string $selectedContainerKey,
        ?int $selectedWidgetIndex,
        ?int $layoutPageCount = null,
    ): LayoutBuilderTreeData {
        $widgetCount = 0;

        $treeContainers = collect($containers)
            ->map(function (array $container, string $containerKey) use ($containerWidgets, $assets, $page, $selectedContainerKey, $selectedWidgetIndex, &$widgetCount): LayoutBuilderTreeContainerData {
                $widgets = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];

                $treeWidgets = collect($widgets)
                    ->map(function (mixed $containerWidget, int $widgetIndex) use ($containerKey, $containerWidgets, $assets, $page, $selectedContainerKey, $selectedWidgetIndex): ?LayoutBuilderTreeWidgetData {
                        if (LayoutWidgetData::key(LayoutWidgetData::normalize($containerWidget)) === null) {
                            return null;
                        }

                        $widget = $containerWidgets[$containerKey][$widgetIndex] ?? null;

                        if (! $widget instanceof Widget || $widget->isMissingPlaceholder()) {
                            return new LayoutBuilderTreeWidgetData(
                                nodeId: $this->widgetNodeId($containerKey, $widgetIndex),
                                containerKey: $containerKey,
                                widgetIndex: $widgetIndex,
                                widgetKey: is_array($containerWidget) && is_string(data_get($containerWidget, 'widget_key'))
                                    ? data_get($containerWidget, 'widget_key')
                                    : null,
                                label: __('capell-layout-builder::message.missing_widget_heading'),
                                typeLabel: null,
                                icon: 'heroicon-o-exclamation-triangle',
                                assetCount: count($assets[$containerKey][$widgetIndex] ?? []),
                                usesPageContent: false,
                                isSelected: $selectedContainerKey === $containerKey && $selectedWidgetIndex === $widgetIndex,
                                isMissing: true,
                                isHidden: LayoutContainerVisibility::isHidden($containerWidget),
                            );
                        }

                        $previewData = ResolveAdminWidgetPreviewDataAction::run(
                            widget: $widget,
                            containerWidget: is_array($containerWidget) ? $containerWidget : [],
                            page: $page,
                            assetCount: count($assets[$containerKey][$widgetIndex] ?? []),
                            hasPageAssets: $this->hasPageAssets($assets[$containerKey][$widgetIndex] ?? []),
                        );

                        return new LayoutBuilderTreeWidgetData(
                            nodeId: $this->widgetNodeId($containerKey, $widgetIndex),
                            containerKey: $containerKey,
                            widgetIndex: $widgetIndex,
                            widgetKey: is_array($containerWidget) && is_string(data_get($containerWidget, 'widget_key'))
                                ? data_get($containerWidget, 'widget_key')
                                : $widget->key,
                            label: $previewData->title ?: $previewData->label,
                            typeLabel: $previewData->typeLabel,
                            icon: $previewData->icon ?: 'heroicon-o-cube',
                            assetCount: $previewData->assetCount,
                            usesPageContent: $previewData->usesPageContent,
                            isSelected: $selectedContainerKey === $containerKey && $selectedWidgetIndex === $widgetIndex,
                            isHidden: LayoutContainerVisibility::isHidden($containerWidget),
                        );
                    })
                    ->filter()
                    ->values()
                    ->all();

                $widgetCount += count($treeWidgets);

                return new LayoutBuilderTreeContainerData(
                    nodeId: $this->containerNodeId($containerKey),
                    key: $containerKey,
                    label: (string) ($container['meta']['name'] ?? Str::of($containerKey)->headline()),
                    areaLabel: is_string($container['meta']['area'] ?? null) ? Str::of($container['meta']['area'])->headline()->toString() : null,
                    widgetCount: count($treeWidgets),
                    isSelected: $selectedContainerKey === $containerKey && $selectedWidgetIndex === null,
                    widgets: $treeWidgets,
                    isHidden: LayoutContainerVisibility::isHidden($container),
                    isShownOnEveryPage: $this->isShownOnEveryPage($container),
                );
            })
            ->values()
            ->all();

        return new LayoutBuilderTreeData(
            containers: $treeContainers,
            containerCount: count($treeContainers),
            widgetCount: $widgetCount,
            signature: hash('sha256', json_encode([$containers, array_keys($containerWidgets), $assets, $selectedContainerKey, $selectedWidgetIndex], JSON_THROW_ON_ERROR)),
            layoutPageCount: $layoutPageCount,
        );
    }

    /**
     * @param  array<string, mixed>  $container
     */
    private function isShownOnEveryPage(array $container): bool
    {
        $area = data_get($container, 'meta.area');

        return is_string($area) && in_array(Str::slug($area), self::SITE_WIDE_AREAS, true);
    }

    private function containerNodeId(string $containerKey): string
    {
        return hash('xxh128', 'container:' . $containerKey);
    }

    private function widgetNodeId(string $containerKey, int $widgetIndex): string
    {
        return hash('xxh128', 'widget:' . $containerKey . ':' . $widgetIndex);
    }

    /**
     * @param  array<int, array<string, mixed>>  $assets
     */
    private function hasPageAssets(array $assets): bool
    {
        return array_any($assets, fn (array $asset): bool => isset($asset['pageable_type'], $asset['pageable_id']));
    }
}
