<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Data\LayoutBuilderTreeData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The page's saved layout as the visual editor's structure tree lists it: each
 * container with its widgets, named the same way, for the page form's outline.
 */
final class BuildPageOutlineAction
{
    use AsFake;
    use AsObject;

    public function handle(Layout $layout, ?Pageable $page): LayoutBuilderTreeData
    {
        $containers = $this->containers($layout);

        return BuildLayoutBuilderTreeAction::run(
            containers: $containers,
            containerWidgets: $this->containerWidgets($containers),
            assets: [],
            page: $page,
            selectedContainerKey: null,
            selectedWidgetIndex: null,
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function containers(Layout $layout): array
    {
        $stored = $layout->getAttribute('containers');
        $containers = [];

        foreach (is_array($stored) ? $stored : [] as $key => $container) {
            $container = is_array($container) ? $container : [];

            $containers[(string) $key] = [
                'widgets' => is_array($container['widgets'] ?? null) ? $container['widgets'] : [],
                'meta' => is_array($container['meta'] ?? null) ? $container['meta'] : [],
            ];
        }

        return $containers;
    }

    /**
     * Each placed widget, loaded once by key; a deleted widget keeps its place as missing.
     *
     * @param  array<string, array<string, mixed>>  $containers
     * @return array<string, array<int, Widget>>
     */
    private function containerWidgets(array $containers): array
    {
        $keys = [];

        foreach ($containers as $container) {
            $placed = $container['widgets'] ?? [];

            foreach (is_array($placed) ? $placed : [] as $containerWidget) {
                $key = LayoutWidgetData::key(LayoutWidgetData::normalize($containerWidget));

                if ($key !== null) {
                    $keys[$key] = true;
                }
            }
        }

        $widgets = $keys === []
            ? collect()
            : Widget::query()
                // What the editor's structure tree reads to name each widget.
                ->with([
                    'blueprint',
                    'type',
                    'translation' => static fn (Builder $query): Builder => $query->orderBy('language_id'),
                ])
                ->whereIn('key', array_keys($keys))
                ->get()
                ->keyBy('key');

        $containerWidgets = [];

        foreach ($containers as $containerKey => $container) {
            $placed = $container['widgets'] ?? [];

            foreach (is_array($placed) ? $placed : [] as $widgetIndex => $containerWidget) {
                $key = LayoutWidgetData::key(LayoutWidgetData::normalize($containerWidget));

                if ($key === null) {
                    continue;
                }

                $widget = $widgets->get($key);
                $containerWidgets[$containerKey][(int) $widgetIndex] = $widget instanceof Widget ? $widget : Widget::missingPlaceholder($key);
            }
        }

        return $containerWidgets;
    }
}
