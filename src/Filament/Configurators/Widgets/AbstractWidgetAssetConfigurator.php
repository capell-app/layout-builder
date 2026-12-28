<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetAssetSchemaExtender;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\SchemaExtenderEnum;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

abstract class AbstractWidgetAssetConfigurator implements ConfiguratorInterface
{
    use HasConfigurator;

    protected static ConfiguratorTypeEnumInterface $configuratorType = ConfiguratorTypeEnum::WidgetAsset;

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    abstract protected function getAssetSchema(Schema $configurator): array;

    /**
     * @return iterable<int, mixed>
     */
    public static function getExtenders(): iterable
    {
        return app()->tagged(SchemaExtenderEnum::WidgetAsset->value);
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    public function make(Schema $configurator): array
    {
        $record = $configurator->getRecord();
        $item = $record instanceof WidgetAsset ? $record->loadMissing('asset')->asset : null;

        // Reading a relationship saves it, so an item that is saved as a draft is bound to the form directly.
        $grid = $this->savesOutsideTheRow($item)
            ? Grid::make()->statePath('asset')->model($item)
            : Grid::make()->relationship('asset');

        return [
            $grid
                ->columnSpanFull()
                ->schema($this->extendAssetComponents($configurator, $this->getAssetSchema($configurator))),
        ];
    }

    protected function savesOutsideTheRow(?Model $item): bool
    {
        return $item instanceof Model && $item->exists && WidgetItemDraftBridge::keepsDraftsOf($item);
    }

    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $components
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function extendAssetComponents(Schema $configurator, array $components): array
    {
        foreach (static::getExtenders() as $extender) {
            if ($extender instanceof WidgetAssetSchemaExtender) {
                $components = $extender->extendAssetComponents($configurator, $components);
            }
        }

        return $components;
    }
}
