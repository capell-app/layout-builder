<?php

declare(strict_types=1);

namespace Capell\Hero\Filament\Extenders;

use Capell\Hero\Filament\Components\Forms\HeroBackgroundSchema;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetAssetSchemaExtender;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

final class HeroBackgroundWidgetAssetSchemaExtender implements WidgetAssetSchemaExtender
{
    public function extendAssetComponents(Schema $schema, array $components): array
    {
        $record = $schema->getRecord();
        $asset = $record instanceof WidgetAsset ? $record->asset : $record;

        // Widget assets can be any model, and the background uploads need one that holds media. Filament
        // loads media relationships for hidden fields too, so the fields are left out altogether.
        if ($asset instanceof Model && ! $asset instanceof HasMedia) {
            return $components;
        }

        $withUploads = ! $record instanceof WidgetAsset || HeroBackgroundSchema::showsUploads($record);

        return [
            ...$components,
            ...HeroBackgroundSchema::asset($withUploads),
        ];
    }

    public function extendRepeaterComponents(array $components): array
    {
        return [
            ...$components,
            ...HeroBackgroundSchema::asset(),
        ];
    }
}
