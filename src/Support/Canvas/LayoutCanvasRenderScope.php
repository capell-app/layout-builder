<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Canvas;

/**
 * On only while the visual editor renders its canvas, so sections the public page
 * leaves out (empty ones) can still be selected and dropped into.
 */
final class LayoutCanvasRenderScope
{
    private bool $active = false;

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $render
     * @return TReturn
     */
    public function run(callable $render): mixed
    {
        $previous = $this->active;
        $this->active = true;

        try {
            return $render();
        } finally {
            $this->active = $previous;
        }
    }
}
