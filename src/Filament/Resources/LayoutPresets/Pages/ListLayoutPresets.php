<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\LayoutPresets\Pages;

use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\LayoutPresetResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Override;

final class ListLayoutPresets extends ListRecords
{
    #[Override]
    public static function getResource(): string
    {
        return LayoutPresetResource::class;
    }

    /** Layouts and Layout Presets are two tabs of one place. */
    #[Override]
    public function content(Schema $schema): Schema
    {
        $content = parent::content($schema);

        return $content->components([
            View::make('capell-layout-builder::filament.resources.layout-tabs')->viewData(['presetsActive' => true]),
            ...$content->getComponents(withOriginalKeys: true),
        ]);
    }
}
