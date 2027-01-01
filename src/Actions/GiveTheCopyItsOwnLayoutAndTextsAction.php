<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Data\LayoutPresetLinkData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Admin\SharedEverywhereWidgets;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\WidgetNameOnPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Gives a copied page a layout and widgets of its own, so that no change to one page shows on the other. The layout of the
 * original is only read. Areas linked to a saved layout, saved sections placed in a widget and the widgets that
 * {@see SharedEverywhereWidgets} names stay shared.
 *
 * @method static void run(Page $original, Page $copy)
 */
final class GiveTheCopyItsOwnLayoutAndTextsAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $original, Page $copy): void
    {
        $layout = $copy->layout()->first();

        if (! $layout instanceof Layout) {
            return;
        }

        DB::transaction(function () use ($original, $copy, $layout): void {
            GiveThePageItsOwnLayoutAction::run($layout, $copy, change: function (Layout $own) use ($original, $copy): void {
                $own->update(['containers' => $this->withOwnWidgets((array) $own->containers, $original, $copy)]);
            });
        });

        $copy->refresh();
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @return array<array-key, mixed>
     */
    private function withOwnWidgets(array $containers, Page $original, Page $copy): array
    {
        $widgets = $this->widgetsIn($containers);

        foreach ($containers as $containerKey => $container) {
            if (! is_array($container) || ! is_array($container['widgets'] ?? null) || $this->isLinked($container)) {
                continue;
            }

            foreach ($container['widgets'] as $index => $placed) {
                $placed = LayoutWidgetData::normalize($placed);
                $widget = $widgets->get(LayoutWidgetData::key($placed) ?? '');

                if (! $widget instanceof Widget) {
                    continue;
                }

                $items = $this->itemsShownAt($widget, $original, (string) $containerKey, LayoutWidgetData::occurrence($placed));

                if (SharedEverywhereWidgets::includes($widget, hasItems: $items->isNotEmpty())) {
                    continue;
                }

                // The copied page has these items in the original's widget. They move into its own one.
                $this->itemsOf($copy, $widget, (string) $containerKey, LayoutWidgetData::occurrence($placed))->get()->each->delete();
                $items->whereNotNull('pageable_id')->each(static fn (WidgetAsset $item): WidgetAsset => $item->forceFill(['pageable_id' => $copy->getKey()]));

                $container['widgets'][$index] = [
                    ...$placed,
                    'widget_key' => MakeIndependentWidgetCopyAction::run($widget, $items, WidgetNameOnPage::for($widget, $original, $copy))->key,
                    'occurrence' => 1,
                ];
            }

            $containers[$containerKey] = $container;
        }

        return $containers;
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @return Collection<string, Widget>
     */
    private function widgetsIn(array $containers): Collection
    {
        $keys = [];

        foreach ($containers as $container) {
            foreach (LayoutWidgetData::fromContainer(is_array($container) ? $container : []) as $placed) {
                $keys[] = LayoutWidgetData::key($placed);
            }
        }

        /** @var Collection<string, Widget> */
        return Widget::query()->with('blueprint')->withExists(['translations', 'media'])->whereIn('key', array_unique($keys))->get()->keyBy('key');
    }

    /**
     * As visitors see it: the items a page placed here stand in for the widget's own.
     *
     * @return Collection<int, WidgetAsset>
     */
    private function itemsShownAt(Widget $widget, Page $page, string $containerKey, int $occurrence): Collection
    {
        $own = $this->itemsOf($page, $widget, $containerKey, $occurrence)->ordered()->get();

        return $own->isNotEmpty() ? $own : WidgetAsset::query()
            ->where('widget_id', $widget->getKey())
            ->whereNull(['pageable_type', 'pageable_id'])
            ->where('occurrence', $occurrence)
            ->ordered()
            ->get();
    }

    /** @return Builder<WidgetAsset> */
    private function itemsOf(Page $page, Widget $widget, string $containerKey, int $occurrence): Builder
    {
        return WidgetAsset::query()->where([
            'widget_id' => $widget->getKey(),
            'pageable_type' => $page->getMorphClass(),
            'pageable_id' => $page->getKey(),
            'container' => $containerKey,
            'occurrence' => $occurrence,
        ]);
    }

    /** @param  array<array-key, mixed>  $container */
    private function isLinked(array $container): bool
    {
        return is_array($container['meta'] ?? null) && LayoutPresetLinkData::fromMeta($container['meta']) instanceof LayoutPresetLinkData;
    }
}
