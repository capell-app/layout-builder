<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Canvas;

/**
 * On only while the visual editor renders its canvas, so sections the public page
 * leaves out (empty ones) can still be selected and dropped into, and what is typed
 * in the panel can be drawn before it is saved.
 */
final class LayoutCanvasRenderScope
{
    private bool $active = false;

    private ?UnsavedPanelValues $unsaved = null;

    /** @var list<array<array-key, mixed>> */
    private array $newItems = [];

    public function isActive(): bool
    {
        return $this->active;
    }

    /** What is typed and not saved, for the drawing under way. Always null for a visitor. */
    public function unsaved(): ?UnsavedPanelValues
    {
        return $this->active ? $this->unsaved : null;
    }

    /**
     * The pages, sections and pictures somebody put in a widget and has not saved, for the drawing under way.
     *
     * @return list<array<array-key, mixed>>
     */
    public function newItems(): array
    {
        return $this->active ? $this->newItems : [];
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $render
     * @param  array<array-key, mixed>  $assets  the items of the layout in the editor, by section and place
     * @return TReturn
     */
    public function run(callable $render, ?UnsavedPanelValues $unsaved = null, array $assets = []): mixed
    {
        $previous = [$this->active, $this->unsaved, $this->newItems];
        $this->active = true;
        $this->unsaved = $unsaved;
        // What is saved has an id, and comes from the database.
        $this->newItems = array_values(collect($assets)
            ->filter(static fn (mixed $places): bool => is_array($places))
            ->flatten(2)
            ->filter(static fn (mixed $item): bool => is_array($item) && ! isset($item['id']) && isset($item['widget_id'], $item['asset_type'], $item['asset_id']))
            ->all());

        try {
            return $render();
        } finally {
            [$this->active, $this->unsaved, $this->newItems] = $previous;
        }
    }
}
