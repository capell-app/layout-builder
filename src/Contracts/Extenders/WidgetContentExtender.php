<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Contracts\Extenders;

use Capell\LayoutBuilder\Enums\SchemaExtenderEnum;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;

/**
 * Gives a widget its own fields, for a widget whose view reads its words from `meta` and not from its translations.
 *
 * The fields take the place of the translated title and text, which such a view never prints. Each names its own state
 * path (`meta.heading`). Return an empty list for a component of another package.
 */
interface WidgetContentExtender
{
    public const string TAG = SchemaExtenderEnum::Widget->value;

    /**
     * @param  string  $component  the key of the component that draws the widget
     * @return list<Component>
     */
    public function contentComponents(Schema $schema, string $component): array;
}
