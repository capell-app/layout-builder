<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Support;

use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Closure;

use function Livewire\before;

use PHPUnit\Framework\Assert;

/**
 * Watches every call a test makes to the page builder, so a new action is checked by its own test: when it leaves the
 * layout changed and unsaved, the layout as it was has to be one press of Undo (or of Redo, after an Undo) away.
 */
final class UndoStepWatch
{
    public static function watch(): void
    {
        before('call', static function (object $component, string $method): ?Closure {
            if (! $component instanceof LayoutBuilder) {
                return null;
            }

            $before = self::asSeen($component->containers, $component->assets);

            return static function () use ($component, $method, $before): void {
                if (! $component->layoutModified || self::asSeen($component->containers, $component->assets) === $before) {
                    return;
                }

                $onePressAway = [...array_slice($component->layoutUndoSnapshots, -1), ...array_slice($component->layoutRedoSnapshots, -1)];

                Assert::assertTrue(
                    array_any($onePressAway, static fn (array $step): bool => self::asSeen($step['containers'] ?? null, $step['assets'] ?? null) === $before),
                    sprintf('[%s] changed the layout, and one Undo does not take back exactly that. Report the change with layoutUpdated().', $method),
                );
            };
        });
    }

    /**
     * The areas with their widgets, and which items stand in them. The editor writes an item out in full the next time
     * it loads it, which changes nothing for the person.
     *
     * @return array{array<array-key, mixed>, list<string>}
     */
    private static function asSeen(mixed $containers, mixed $assets): array
    {
        $items = [];

        foreach (is_array($assets) ? $assets : [] as $containerKey => $widgets) {
            foreach (is_array($widgets) ? $widgets : [] as $widgetIndex => $widgetItems) {
                foreach (is_array($widgetItems) ? $widgetItems : [] as $item) {
                    $item = is_array($item) ? $item : [];
                    $items[] = json_encode([$containerKey, $widgetIndex, ...array_map(
                        static fn (string $key): string => is_scalar($item[$key] ?? null) ? (string) $item[$key] : '',
                        ['asset_type', 'asset_id', 'pageable_id'],
                    ), $item['meta'] ?? []], JSON_THROW_ON_ERROR);
                }
            }
        }

        return [is_array($containers) ? $containers : [], $items];
    }
}
