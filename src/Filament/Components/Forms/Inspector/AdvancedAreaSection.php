<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Inspector;

use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** The closed group for the few people who set up an area by hand. The area's key stands in it, and nowhere else. */
final class AdvancedAreaSection extends Section
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->collapsed()->icon(Heroicon::OutlinedWrenchScrewdriver)->columnSpanFull();
    }

    /**
     * The same settings, with this field first in their Advanced group. Settings without one get it as their last group.
     *
     * @param  list<mixed>  $components
     * @return list<mixed>
     */
    public static function with(array $components, Component $field): array
    {
        $advanced = array_find($components, static fn (mixed $component): bool => $component instanceof self);

        if ($advanced instanceof self) {
            $settings = $advanced->getDefaultChildComponents();
            $settings = $settings instanceof Schema ? $settings->getComponents(withHidden: true) : $settings;
            $advanced->schema([$field, ...array_values($settings)]);

            return $components;
        }

        return [...$components, self::make(__('capell-layout-builder::generic.advanced'))->schema([$field])];
    }
}
