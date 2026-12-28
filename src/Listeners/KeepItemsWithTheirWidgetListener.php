<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Listeners;

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Data\WidgetPositionData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\KeptWidgetItems;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\PageItemsLock;
use Capell\LayoutBuilder\Support\ParkedWidgetItems;
use Capell\LayoutBuilder\Support\WidgetPositionChanges;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use WeakMap;

/**
 * Every page on a layout stores its own items by the position of the widget that shows them. Whatever code saves the
 * layout, this moves those items along with their widget, on every page that uses it.
 *
 * It looks at positions only. Drafts, workspace copies, deleted pages, other sites and scheduled or hidden items all move
 * alike, and what each person may see is decided where it was before.
 */
final class KeepItemsWithTheirWidgetListener
{
    /** @var WeakMap<Layout, array{before: array<array-key, mixed>, after: array<array-key, mixed>|null}> */
    private WeakMap $saves;

    public function __construct()
    {
        $this->saves = new WeakMap;
    }

    public function handleSaving(Layout $layout): void
    {
        // A save that something else called off must not be finished by the next one.
        unset($this->saves[$layout]);

        if (! $layout->isDirty('containers')) {
            return;
        }

        $containers = $this->areas($layout->getAttribute('containers'));

        if ($layout->exists) {
            // Other code may save a layout it read a while ago, and the items are where the stored one has them.
            $stored = Layout::query()->withoutGlobalScopes()->whereKey($layout->getKey())->first(['id', 'containers']);
            $this->saves[$layout] = ['before' => $this->areas($stored?->getAttribute('containers')), 'after' => $containers];
        }

        if ($containers !== []) {
            $layout->setAttribute('containers', LayoutWidgetData::withoutOrigins($containers));
        }

        // Two alike widgets that swap places leave the same areas behind. The items still have to follow, cached pages have
        // to be made again, and someone else who has this layout open has to be told that it changed.
        if ($layout->exists && ! $layout->isDirty() && LayoutWidgetData::changesPlaces($containers)) {
            $layout->setUpdatedAt(max(now(), $layout->updated_at?->addSecond() ?? now()));
        }
    }

    public function handleUpdated(Layout $layout): void
    {
        $save = $this->saves[$layout] ?? null;

        if (! isset($save['after'])) {
            return;
        }

        $this->saves[$layout] = ['before' => $save['before'], 'after' => null];
        DB::transaction(function () use ($layout, $save): void {
            // Nobody can be saving an item in a widget the layout did not have. That is so for the first layouts of a site, which
            // are saved during installation, when not every page type is ready to be used yet.
            if ($this->widgets([$save['before']])->isNotEmpty()) {
                PageItemsLock::lockPagesOf($layout);
            }

            $this->moveItems($layout, $save['before'], $save['after']);
        });
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    private function moveItems(Layout $layout, array $before, array $after): void
    {
        $widgets = $this->widgets([$before, $after]);
        $parked = $this->parkedItems($layout, $widgets, $before, $after);
        $changes = new WidgetPositionChanges($before, $after, array_keys($parked));
        $this->takeBackWhatIsCertain($layout, $changes);

        foreach ($changes->takesBack as $id => $area) {
            $parked[$id] = $this->itemsParkedIn($layout, $widgets, $area, Str::afterLast($id, '|'));
        }

        // Read every position before writing any: two widgets can swap places.
        $moving = array_map(fn (array $move): array => [...$move, 'ids' => $this->itemsAt($layout, $widgets, $move['from'])], $changes->moves);
        $orphaned = array_map(fn (WidgetPositionData $position): array => [$position, $this->itemsAt($layout, $widgets, $position)], $changes->removed);
        $markBefore = ParkedWidgetItems::layoutMark($before);

        foreach ($orphaned as [$position, $ids]) {
            $area = ParkedWidgetItems::area($markBefore, $position->containerKey, $position->occurrence);

            // The same layout can lose a widget twice. Only what a page showed there last may come back.
            $this->park($this->olderParkedItems($layout, $widgets, $position, $area), ParkedWidgetItems::area(ParkedWidgetItems::OLDER, $position->containerKey, $position->occurrence));
            $this->park($ids, $area);
        }

        $froms = array_map(static fn (array $move): string => $move['from']->id(), $moving);

        foreach ($moving as $move) {
            if (in_array($move['to']->id(), $froms, true)) {
                $this->park($this->itemsAt($layout, $widgets, $move['to']), ParkedWidgetItems::area($markBefore, $move['to']->containerKey, $move['to']->occurrence));
            }
        }

        // What is stored where a widget arrives was left by an earlier one, so it is not this widget's to show.
        foreach ([...array_column($moving, 'to'), ...$changes->added] as $position) {
            $startsEmpty = isset($changes->startsEmpty[$position->id()]) || isset($parked[$position->id()]);

            if ($startsEmpty || in_array($position, array_column($moving, 'to'), true)) {
                $this->park($this->itemsAt($layout, $widgets, $position), ParkedWidgetItems::area(ParkedWidgetItems::LEFT, $position->containerKey, $position->occurrence));
            }
        }

        foreach ($moving as $move) {
            $this->place($move['ids'], $move['to'], $move['from']->widgetKey === $move['to']->widgetKey ? null : $this->liveWidget($widgets, $move['to']));
        }

        foreach ($changes->added as $position) {
            if (! isset($changes->startsEmpty[$position->id()])) {
                $this->place($parked[$position->id()] ?? [], $position);
            }
        }
    }

    /**
     * Other code only hands over the new areas. A widget it adds takes back what the only one like it left there, unless
     * it adds two of them.
     */
    private function takeBackWhatIsCertain(Layout $layout, WidgetPositionChanges $changes): void
    {
        $alike = [];

        foreach ($changes->unexplained as $position) {
            $alike[$position->containerKey . '|' . $position->widgetKey][] = $position;
        }

        foreach ($alike as $positions) {
            $set = count($positions) === 1
                ? KeptWidgetItems::onlySetFor($layout, $positions[0]->containerKey, $positions[0]->widgetKey, $changes->removed, array_values($changes->takesBack))
                : null;

            if ($set !== null) {
                $changes->takeBack($positions[0], $set);
            }
        }
    }

    /**
     * Items whose widget was removed from exactly the layout that is now put back.
     *
     * @param  Collection<int, Widget>  $widgets
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $containers
     * @return array<string, list<int>>
     */
    private function parkedItems(Layout $layout, Collection $widgets, array $before, array $containers): array
    {
        $marks = array_filter(
            array_unique([ParkedWidgetItems::layoutMark($containers), ParkedWidgetItems::earlierLayoutMark($containers)]),
            static fn (string $mark): bool => $widgets->isNotEmpty() && WidgetAsset::query()->where('container', 'like', '#' . $mark . '#%')->exists(),
        );
        $parked = [];

        foreach ($containers as $containerKey => $container) {
            foreach (LayoutWidgetData::fromContainer(is_array($container) ? $container : []) as $placement) {
                $position = LayoutWidgetData::position((string) $containerKey, $placement);
                $ids = [];

                foreach ($marks as $mark) {
                    $ids = $ids === [] ? $this->itemsParkedIn($layout, $widgets, ParkedWidgetItems::area($mark, $position->containerKey, $position->occurrence), $position->widgetKey) : $ids;
                }

                // A widget that this save leaves alone keeps the items it has now.
                if ($ids !== [] && (! $this->staysAsItIs($before, $position, $placement) || $this->itemsAt($layout, $widgets, $position) === [])) {
                    $parked[$position->id()] = $ids;
                }
            }
        }

        return $parked;
    }

    /**
     * @param  Collection<int, Widget>  $widgets
     * @return list<int>
     */
    private function itemsParkedIn(Layout $layout, Collection $widgets, string $area, string $widgetKey): array
    {
        return $this->ids(KeptWidgetItems::onPagesOf($layout, $widgets->where('key', $widgetKey))
            ->where('container', $area)
            ->where('occurrence', '>=', ParkedWidgetItems::FIRST_POSITION));
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<string, mixed>  $placement
     */
    private function staysAsItIs(array $before, WidgetPositionData $position, array $placement): bool
    {
        $container = $before[$position->containerKey] ?? null;

        return array_any(
            LayoutWidgetData::fromContainer(is_array($container) ? $container : []),
            static fn (array $was): bool => LayoutWidgetData::position($position->containerKey, $was)->id() === $position->id()
                && ParkedWidgetItems::layoutMark([['widgets' => [$was]]]) === ParkedWidgetItems::layoutMark([['widgets' => [$placement]]]),
        );
    }

    /**
     * @param  Collection<int, Widget>  $widgets
     * @return list<int>
     */
    private function itemsAt(Layout $layout, Collection $widgets, WidgetPositionData $position): array
    {
        return $this->ids(KeptWidgetItems::onPagesOf($layout, $widgets->where('key', $position->widgetKey))
            ->where('container', $position->containerKey)
            ->where('occurrence', $position->occurrence));
    }

    /**
     * Items parked in this area earlier, on the pages that are about to have others parked there.
     *
     * @param  Collection<int, Widget>  $widgets
     * @return list<int>
     */
    private function olderParkedItems(Layout $layout, Collection $widgets, WidgetPositionData $position, string $area): array
    {
        $rows = new WidgetAsset;

        return $this->ids(KeptWidgetItems::onPagesOf($layout, $widgets->where('key', $position->widgetKey))
            ->where('container', $area)
            ->whereExists(static fn (QueryBuilder $query): QueryBuilder => $query
                ->from($rows->getTable(), 'leaving')
                ->whereColumn('leaving.widget_id', $rows->qualifyColumn('widget_id'))
                ->whereColumn('leaving.pageable_type', $rows->qualifyColumn('pageable_type'))
                ->whereColumn('leaving.pageable_id', $rows->qualifyColumn('pageable_id'))
                ->whereColumn('leaving.workspace_id', $rows->qualifyColumn('workspace_id'))
                ->where('leaving.container', $position->containerKey)
                ->where('leaving.occurrence', $position->occurrence)));
    }

    /**
     * As they are now: this transaction can have read them before somebody added one.
     *
     * @param  Builder<WidgetAsset>  $rows
     * @return list<int>
     */
    private function ids(Builder $rows): array
    {
        return array_values(array_map(intval(...), array_filter($rows->toBase()->lockForUpdate()->pluck('id')->all(), is_numeric(...))));
    }

    /** @param list<int> $ids */
    private function park(array $ids, string $area): void
    {
        $this->write($ids, ['container' => $area, 'occurrence' => DB::raw(ParkedWidgetItems::FIRST_POSITION . ' + id')]);
    }

    /** @param list<int> $ids */
    private function place(array $ids, WidgetPositionData $position, ?Widget $widget = null): void
    {
        $this->write($ids, [
            'container' => $position->containerKey,
            'occurrence' => $position->occurrence,
            ...($widget instanceof Widget ? ['widget_id' => $widget->id] : []),
        ]);
    }

    /**
     * In batches, so a layout with thousands of pages never locks them all in one statement. A move is not an edit, so
     * the rows keep their dates.
     *
     * @param  list<int>  $ids
     * @param  array<string, int|string|Expression>  $values
     */
    private function write(array $ids, array $values): void
    {
        $size = config('capell-layout-builder.bulk_change_asset_delete_chunk_size');

        foreach (array_chunk($ids, min(1000, max(1, is_numeric($size) ? (int) $size : 500))) as $chunk) {
            WidgetAsset::query()->toBase()->whereIn('id', $chunk)->update($values);
        }
    }

    /**
     * @param  list<array<array-key, mixed>>  $layouts
     * @return Collection<int, Widget>
     */
    private function widgets(array $layouts): Collection
    {
        $keys = [];

        foreach ($layouts as $containers) {
            foreach ($containers as $container) {
                foreach (LayoutWidgetData::fromContainer(is_array($container) ? $container : []) as $placement) {
                    $keys[LayoutWidgetData::key($placement)] = true;
                }
            }
        }

        return Widget::query()->withoutGlobalScopes()->whereIn('key', array_map(strval(...), array_keys($keys)))->get();
    }

    /** @param Collection<int, Widget> $widgets */
    private function liveWidget(Collection $widgets, WidgetPositionData $position): ?Widget
    {
        return $widgets->where('key', $position->widgetKey)->sortBy(static fn (Widget $widget): bool => $widget->getAttribute('deleted_at') !== null)->first();
    }

    /** @return array<array-key, mixed> */
    private function areas(mixed $containers): array
    {
        return is_array($containers) ? $containers : [];
    }
}
