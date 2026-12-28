<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\ParkedWidgetItems;

/**
 * A page's older version stores its items where their widgets were then. The layout is not rolled back with the page, so
 * the items have to go where those widgets are now.
 */
final readonly class RestoredItemPositions
{
    /** @var array<string, array{container: string, occurrence: int}> the layout's widgets, by position */
    private array $widgets;

    /** @var array<string, int> how many widgets there are of each key */
    private array $alike;

    /** @var array<int, string> */
    private array $keys;

    /**
     * @param  list<array<array-key, mixed>>  $then  the rows the older version has
     * @param  array<int, array<array-key, mixed>>  $now  the rows the page has now, by id
     * @param  bool  $sameLayout  the page is on the layout it was on until now, so its rows say where that layout's widgets went
     */
    public function __construct(Layout $layout, private array $then, private array $now, private bool $sameLayout)
    {
        $containers = $layout->getAttribute('containers');
        $widgets = [];
        $alike = [];

        foreach (is_array($containers) ? $containers : [] as $containerKey => $container) {
            foreach (LayoutWidgetData::fromContainer(is_array($container) ? $container : []) as $placement) {
                $key = (string) LayoutWidgetData::key($placement);
                $occurrence = LayoutWidgetData::occurrence($placement);
                $widgets[$this->position($key, (string) $containerKey, $occurrence)] = ['container' => (string) $containerKey, 'occurrence' => $occurrence];
                $alike[$key] = ($alike[$key] ?? 0) + 1;
            }
        }

        $this->widgets = $widgets;
        $this->alike = $alike;
        $this->keys = Widget::query()->withoutGlobalScopes()->whereKey(array_filter(array_column([...$then, ...$now], 'widget_id'), is_numeric(...)))
            ->get(['id', 'key'])->mapWithKeys(static fn (Widget $widget): array => [$widget->id => (string) $widget->key])->all();
    }

    /**
     * Where a row of the older version goes: the same widget at its place in the layout as it is now. A widget nobody can
     * point out keeps its items where they were, and the editor lists them as left over.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function place(array $row): array
    {
        $key = $this->keyOf($row);
        $alongside = array_filter($this->then, fn (array $other): bool => $this->positionOf($other) === $this->positionOf($row));
        // An item nobody edited since can only have moved with its widget, and keeps its date then.
        $moved = array_values(array_filter(array_map(fn (array $other): ?array => $this->movedWithItsWidget($other), $alongside)))[0] ?? null;

        if ($moved !== null) {
            return $this->at($row, $moved);
        }

        if (isset($this->widgets[$this->positionOf($row)])) {
            return $row;
        }

        $edited = $this->sameLayout ? array_find(
            array_map(fn (array $other): array => $this->now[$this->idOf($other)] ?? [], $alongside),
            fn (array $now): bool => $now !== [] && isset($this->widgets[$this->positionOf($now)]),
        ) : null;

        return match (true) {
            $edited !== null => $this->at($row, $edited),
            ($this->alike[$key] ?? 0) === 1 => [...$row, ...array_find($this->widgets, fn (array $widget, string $position): bool => str_ends_with($position, '|' . $key)) ?? []],
            default => $row,
        };
    }

    /**
     * @param  array<array-key, mixed>  $then
     * @return array<array-key, mixed>|null
     */
    private function movedWithItsWidget(array $then): ?array
    {
        $now = $this->now[$this->idOf($then)] ?? null;
        $isUntouched = $now !== null && $this->sameLayout && ($now['updated_at'] ?? null) === ($then['updated_at'] ?? null);

        return $isUntouched && ($this->isKeptAside($now) || isset($this->widgets[$this->positionOf($now)])) ? $now : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<array-key, mixed>  $now
     * @return array<string, mixed>
     */
    private function at(array $row, array $now): array
    {
        return [
            ...$row,
            'widget_id' => $now['widget_id'] ?? $row['widget_id'] ?? null,
            'container' => $now['container'] ?? null,
            'occurrence' => $this->isKeptAside($now) ? ParkedWidgetItems::position($this->idOf($row)) : $now['occurrence'] ?? 1,
        ];
    }

    /** @param  array<array-key, mixed>  $row */
    private function isKeptAside(array $row): bool
    {
        return is_string($row['container'] ?? null) && ParkedWidgetItems::isParked($row['container']);
    }

    /** @param  array<array-key, mixed>  $row */
    private function idOf(array $row): int
    {
        return is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
    }

    /** @param  array<array-key, mixed>  $row */
    private function keyOf(array $row): string
    {
        return is_numeric($row['widget_id'] ?? null) ? $this->keys[(int) $row['widget_id']] ?? '' : '';
    }

    /** @param  array<array-key, mixed>  $row */
    private function positionOf(array $row): string
    {
        return $this->position(
            $this->keyOf($row),
            is_string($row['container'] ?? null) ? $row['container'] : '',
            is_numeric($row['occurrence'] ?? null) ? (int) $row['occurrence'] : 1,
        );
    }

    /** No area key contains "|", so two positions are never the same text. */
    private function position(string $key, string $containerKey, int $occurrence): string
    {
        return implode('|', [$containerKey, $occurrence, $key]);
    }
}
