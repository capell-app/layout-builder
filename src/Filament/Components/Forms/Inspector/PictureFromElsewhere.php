<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Inspector;

use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Core\Actions\ResolveImageSourceDataAction;
use Capell\Core\Data\ImageSourceData;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;

/**
 * The picture that the page shows while nobody chose one: it came with the site's design, and only its address is
 * stored. The panel shows it with Replace, so nobody reads "None" beside a photograph.
 */
final class PictureFromElsewhere
{
    /** The picker's own switch between showing a picture and choosing one. It is never stored. */
    private const string CHOOSING = 'meta.image_source_choosing';

    /** @return list<Component> */
    public static function with(ImageSourcePicker $picker, string $otherwise): array
    {
        $isInSight = static fn (Component $component, Get $get): bool => ! (bool) $get(self::CHOOSING)
            && ! InspectorGroupValue::hasPicture($component->getRecord())
            && self::address($component->getRecord(), $otherwise) !== null;

        return [
            View::make('capell-layout-builder::filament.components.picture-from-elsewhere')
                ->viewData(static fn (Component $component): array => ['address' => self::address($component->getRecord(), $otherwise)])
                ->meta(WidgetContentFields::SHOWS_CONTENT, true)
                ->visible($isInSight),
            $picker->hidden($isInSight),
        ];
    }

    /** Null for an address that the page would not draw either. */
    public static function address(mixed $record, ?string $otherwise): ?string
    {
        $address = $otherwise === null ? null : data_get($record, 'meta.' . $otherwise);
        $source = is_string($address) && trim($address) !== '' ? ResolveImageSourceDataAction::run(trim($address)) : null;

        return $source instanceof ImageSourceData && $source->isRenderable() ? $source->url : null;
    }
}
