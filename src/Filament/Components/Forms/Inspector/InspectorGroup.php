<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Inspector;

use Closure;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;

/**
 * A closed group of fields in the visual editor's panel. Its line says what the fields hold now, so nobody has to open
 * it to find out. The whole line is one button, and a field with an error opens the group it is in.
 */
final class InspectorGroup extends Section
{
    protected string $view = 'capell-layout-builder::filament.components.inspector-group';

    /**
     * The same fields as a tab or section that is already built. Its own condition for being hidden still counts, and
     * a group whose fields are all hidden is not drawn.
     */
    public static function from(Component $source, string $heading, string|Closure|null $value = null): self
    {
        return self::make($heading)
            ->statePath($source->getStatePath(isAbsolute: false))
            ->schema($source->getDefaultChildComponents())
            ->value($value)
            ->hidden(static fn (self $component): bool => $source->container($component->getContainer())->isHidden()
                || $component->getChildSchema()?->getComponents() === []);
    }

    public function value(string|Closure|null $value): static
    {
        return $this->description($value);
    }
}
