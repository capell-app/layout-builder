<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Closure;

/**
 * The panel names its widget by the place it stands in. When a change gives widgets another place, the panel goes along,
 * so what is typed next, and what is typed already, stays with the widget it was meant for.
 */
trait KeepsThePanelOnItsWidget
{
    /**
     * Call it after the layout was changed.
     *
     * @param  Closure(string, int): (array{string, int}|null)  $newPlace  null when the widget is gone
     */
    protected function followWidgets(Closure $newPlace): void
    {
        $chosenContainer = $this->selectedContainerKey;

        if ($chosenContainer !== null && $this->selectedWidgetIndex !== null) {
            $place = $newPlace($chosenContainer, $this->selectedWidgetIndex);
            $place === null ? $this->selectContainer($chosenContainer) : $this->selectWidget(...$place);
        }

        if ($this->inspectorContainerKey === null || $this->inspectorWidgetIndex === null) {
            return;
        }

        $place = $newPlace($this->inspectorContainerKey, $this->inspectorWidgetIndex);

        if ($place === null) {
            $this->closeInspectorWidget();

            return;
        }

        [$this->inspectorContainerKey, $this->inspectorWidgetIndex] = $place;
    }

    /** One widget went from one place to another; the target is counted without it. */
    protected function followMovedWidget(string $fromContainer, int $fromIndex, string $toContainer, int $toIndex): void
    {
        $this->followWidgets(static function (string $container, int $index) use ($fromContainer, $fromIndex, $toContainer, $toIndex): array {
            if ($container === $fromContainer && $index === $fromIndex) {
                return [$toContainer, $toIndex];
            }

            if ($container === $fromContainer && $index > $fromIndex) {
                $index--;
            }

            return [$container, $container === $toContainer && $index >= $toIndex ? $index + 1 : $index];
        });
    }

    protected function followAddedWidget(string $containerKey, int $widgetIndex): void
    {
        $this->followWidgets(static fn (string $container, int $index): array => [
            $container,
            $container === $containerKey && $index >= $widgetIndex ? $index + 1 : $index,
        ]);
    }

    protected function followRenamedContainer(string $oldKey, string $newKey): void
    {
        $this->followWidgets(static fn (string $container, int $index): array => [$container === $oldKey ? $newKey : $container, $index]);

        // The area itself can be what is chosen, and the next new widget goes there.
        if ($this->selectedContainerKey === $oldKey) {
            $this->selectContainer($newKey);
        }
    }

    protected function followRemovedWidget(string $containerKey, int $widgetIndex): void
    {
        $this->followWidgets(static fn (string $container, int $index): ?array => match (true) {
            $container !== $containerKey || $index < $widgetIndex => [$container, $index],
            $index === $widgetIndex => null,
            default => [$container, $index - 1],
        });
    }
}
