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
     * @template TReturn
     *
     * @param  callable(): TReturn  $render
     * @return TReturn
     */
    public function run(callable $render, ?UnsavedPanelValues $unsaved = null): mixed
    {
        $previous = [$this->active, $this->unsaved];
        $this->active = true;
        $this->unsaved = $unsaved;

        try {
            return $render();
        } finally {
            [$this->active, $this->unsaved] = $previous;
        }
    }
}
