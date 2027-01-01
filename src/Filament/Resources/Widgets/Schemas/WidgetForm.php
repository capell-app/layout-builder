<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas;

use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Filament\Contracts\FormConfigurator;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Configurators\ConfiguratorResolver;
use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\DefaultWidgetConfigurator;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\WidgetDrawnFields;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;

class WidgetForm implements FormConfigurator
{
    /** False when the form of a widget's kind came from a package that is not installed any more. */
    public static function isKnownFor(Widget $widget): bool
    {
        if (self::ownConfigurator($widget) !== null) {
            return true;
        }

        $blueprint = $widget->loadMissing('blueprint')->getRelation('blueprint');
        $key = $blueprint instanceof Blueprint ? $blueprint->admin['configurator'] ?? null : null;

        return ! is_string($key) || AdminSurfaceLookup::hasConfigurator(ConfiguratorTypeEnum::Widget, $key);
    }

    public static function configure(Schema $configurator, ?ConfiguratorContextData $context = null): Schema
    {
        $resolver = resolve(ConfiguratorResolver::class);
        $record = $configurator->getRecord();
        $own = $record instanceof Widget ? self::ownConfigurator($record) : null;

        if ($own !== null) {
            return self::fitted(AdminSurfaceLookup::configurator(ConfiguratorTypeEnum::Widget, $own)::configure($configurator), $record);
        }

        $type = null;

        if ($record instanceof Model && $record->relationLoaded('blueprint')) {
            $loadedType = $record->getRelationValue('blueprint');
            $type = $loadedType instanceof Blueprint ? $loadedType : null;
        }

        $typeId = $record instanceof Model
            ? $record->getAttribute('blueprint_id')
            : (self::safeRawState($configurator)['blueprint_id'] ?? null);

        if (! $type instanceof Blueprint && $typeId !== null) {
            /** @var class-string<Blueprint> $model */
            $model = Blueprint::class;

            $type = $model::query()->find($typeId);
        }

        $adminType = $type instanceof Blueprint
            ? $resolver->resolveForType($type, ConfiguratorTypeEnum::Widget, DefaultWidgetConfigurator::getKey())
            : DefaultWidgetConfigurator::class;

        return self::fitted($adminType::configure($configurator), $record);
    }

    /** What the widget does not show on the page is not asked for. */
    private static function fitted(Schema $form, mixed $record): Schema
    {
        return ($record instanceof Widget && $record->exists ? WidgetDrawnFields::keep($form, $record) : $form)->columns();
    }

    /** The widget's own "Configurator" choice. Null when it has none, or when the package that gave it is gone. */
    private static function ownConfigurator(Widget $widget): ?string
    {
        $key = is_array($widget->admin) ? $widget->admin['configurator'] ?? null : null;

        return is_string($key) && $key !== '' && AdminSurfaceLookup::hasConfigurator(ConfiguratorTypeEnum::Widget, $key) ? $key : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function safeRawState(Schema $configurator): ?array
    {
        try {
            $rawState = $configurator->getRawState();

            return $rawState instanceof Arrayable ? $rawState->toArray() : $rawState;
        } catch (ActionNotResolvableException) {
            return null;
        }
    }
}
