<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Components\Forms\KeepsUnshownValues;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Override;

class RegisteredAssetWidgetAssetForm extends AbstractWidgetAssetConfigurator
{
    #[Override]
    protected function getAssetSchema(Schema $configurator): array
    {
        $record = $configurator->getRecord();
        $rawState = $configurator->getRawState();
        $state = $rawState instanceof Arrayable ? $rawState->toArray() : $rawState;
        $assetType = $state['asset_type'] ?? ($record instanceof Model ? $record->getAttribute('asset_type') : null);
        $asset = CapellAdmin::getAsset((string) $assetType);

        $assetConfigurator = clone $configurator;

        if ($record instanceof WidgetAsset) {
            $record->loadMissing('asset');
            $assetConfigurator->record($record->asset);
        }

        return [...$asset->formClass::configure($assetConfigurator)->getComponents(), KeepsUnshownValues::make()];
    }

    #[Override]
    protected function savesOutsideTheRow(?Model $item): bool
    {
        return $item instanceof Model && WidgetItemDraftBridge::handles($item::class);
    }
}
