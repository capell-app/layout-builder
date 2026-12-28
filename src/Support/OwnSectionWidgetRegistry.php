<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\LayoutBuilder\Models\Widget;

/**
 * Lists the widget components that draw their stored sections themselves.
 *
 * The sections of any other widget are drawn by the section renderer, in place of the widget's own view. A package
 * whose component reads its sections itself registers it here, or its view never runs on a public page.
 */
final class OwnSectionWidgetRegistry
{
    /** @var array<string, true> */
    private array $components = [];

    public function register(string $component): self
    {
        $this->components[$component] = true;

        return $this;
    }

    public function draws(Widget $widget): bool
    {
        return isset($this->components[$widget->getMetaComponent() ?? '']);
    }
}
