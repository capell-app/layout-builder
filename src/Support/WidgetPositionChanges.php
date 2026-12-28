<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\LayoutBuilder\Data\WidgetPositionData;

/**
 * Works out where each widget of a layout went when its areas are saved.
 *
 * The editor and bulk changes say where a widget came from. Any other code only hands over the new areas, so a widget is
 * then recognised by its place and settings, and one that cannot be told apart is treated as removed.
 */
final class WidgetPositionChanges
{
    /** @var list<array{from: WidgetPositionData, to: WidgetPositionData}> */
    public array $moves = [];

    /** @var list<WidgetPositionData> */
    public array $removed;

    /** @var list<WidgetPositionData> positions with a widget the layout did not have before */
    public array $added;

    /** @var array<string, true> added positions whose widget is known to be new */
    public array $startsEmpty;

    /** @var array<string, string> the parked area whose items each added position takes back */
    public array $takesBack = [];

    /** @var list<WidgetPositionData> added positions of which nothing says whether the widget was here before */
    public array $unexplained;

    /** @var array<string, array{position: WidgetPositionData, settings: string, origin: string|null, known: bool}> */
    private array $before;

    /** @var array<string, array{position: WidgetPositionData, settings: string, origin: string|null, known: bool}> */
    private array $waiting;

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @param  list<string>  $returning  ids of positions whose removed widget comes back with this save
     */
    public function __construct(array $before, array $after, array $returning = [])
    {
        $this->before = $this->placements($before);
        $this->waiting = $this->placements($after, $this->before);

        $this->matchByOrigin();

        $new = array_filter($this->waiting, static fn (array $placement): bool => $placement['known']);
        $back = array_diff_key(array_intersect_key($this->waiting, array_flip($returning)), $new);
        $this->waiting = array_diff_key($this->waiting, $new, $back);

        $this->match(static fn (array $was, array $is): bool => $was['position']->id() === $is['position']->id() && $was['settings'] === $is['settings']);
        $this->match(static fn (array $was, array $is): bool => $was['settings'] === $is['settings']);
        $this->match(static fn (array $was, array $is): bool => $was['position']->id() === $is['position']->id());
        $this->matchWhatIsLeft();

        $this->removed = array_column(array_values($this->before), 'position');
        $this->unexplained = array_column(array_values($this->waiting), 'position');
        $this->added = array_column([...array_values($new), ...array_values($back), ...array_values($this->waiting)], 'position');
        $this->takesBack = array_filter(array_map(static fn (array $placement): string => $placement['origin'] ?? '', $new), ParkedWidgetItems::isParked(...));
        $this->startsEmpty = array_fill_keys(array_keys(array_diff_key($new, $this->takesBack)), true);
    }

    /** @param string $set as KeptWidgetItems names it */
    public function takeBack(WidgetPositionData $added, string $set): void
    {
        if (ParkedWidgetItems::isParked($set)) {
            $this->takesBack[$added->id()] = $set;

            return;
        }

        $from = array_find($this->removed, static fn (WidgetPositionData $position): bool => $position->id() === $set);

        if ($from === null) {
            return;
        }

        $this->removed = array_values(array_filter($this->removed, static fn (WidgetPositionData $position): bool => $position !== $from));
        $this->added = array_values(array_filter($this->added, static fn (WidgetPositionData $position): bool => $position !== $added));

        if ($set !== $added->id()) {
            $this->moves[] = ['from' => $from, 'to' => $added];
        }
    }

    private function matchByOrigin(): void
    {
        $claims = [];

        foreach ($this->waiting as $id => $placement) {
            if ($placement['origin'] !== null && isset($this->before[$placement['origin']])) {
                $claims[$placement['origin']][] = $id;
            }
        }

        // A repeated widget names the same origin. The items stay with the one in place, or else go with the first.
        foreach ($claims as $origin => $ids) {
            $this->follow($origin, in_array($origin, $ids, true) ? $origin : $ids[0]);
        }
    }

    /** @param callable(array{position: WidgetPositionData, settings: string, origin: string|null, known: bool}, array{position: WidgetPositionData, settings: string, origin: string|null, known: bool}): bool $isSame */
    private function match(callable $isSame): void
    {
        foreach ($this->before as $from => $was) {
            $to = array_find_key($this->waiting, static fn (array $is): bool => $was['position']->widgetKey === $is['position']->widgetKey && $isSame($was, $is));

            if ($to !== null) {
                $this->follow($from, $to);
            }
        }
    }

    /** A renamed area with edited settings. Pairs in order, and only when nothing was added or removed. */
    private function matchWhatIsLeft(): void
    {
        $byWidget = static fn (array $placements): array => array_reduce(array_keys($placements), static function (array $groups, string $id) use ($placements): array {
            $groups[$placements[$id]['position']->widgetKey][] = $id;

            return $groups;
        }, []);
        $waiting = $byWidget($this->waiting);

        foreach ($byWidget($this->before) as $widgetKey => $froms) {
            $tos = $waiting[$widgetKey] ?? [];

            if (count($froms) === count($tos)) {
                array_map($this->follow(...), $froms, $tos);
            }
        }
    }

    private function follow(string $from, string $to): void
    {
        if ($from !== $to) {
            $this->moves[] = ['from' => $this->before[$from]['position'], 'to' => $this->waiting[$to]['position']];
        }

        unset($this->before[$from], $this->waiting[$to]);
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @param  array<string, mixed>  $before  a note that names none of these was made for another arrangement, and says nothing
     * @return array<string, array{position: WidgetPositionData, settings: string, origin: string|null, known: bool}>
     */
    private function placements(array $containers, array $before = []): array
    {
        $placements = [];

        foreach ($containers as $containerKey => $container) {
            foreach (LayoutWidgetData::fromContainer(is_array($container) ? $container : []) as $placement) {
                $position = LayoutWidgetData::position((string) $containerKey, $placement);
                $origin = LayoutWidgetData::origin($placement);
                $placements[$position->id()] ??= [
                    'position' => $position,
                    'settings' => ParkedWidgetItems::layoutMark([['widgets' => [[...$placement, 'occurrence' => 1]]]]),
                    'origin' => $origin,
                    'known' => LayoutWidgetData::knowsOrigin($placement) && ($origin === null || isset($before[$origin]) || ParkedWidgetItems::isParked($origin)),
                ];
            }
        }

        return $placements;
    }
}
