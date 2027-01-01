<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Concerns;

use Aimeos\Nestedset\NestedSet;
use Capell\Admin\Facades\CapellAdmin;
use Capell\ContentSections\Models\Section;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\AssetData;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\LayoutBuilder\Support\Assets\PlaceableAssets;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\MorphToSelect;
use Filament\Forms\Components\MorphToSelect\Type;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * @mixin RelationManager
 */
trait HasAssetsRelationManager
{
    protected static function createResourcesAction(): Action
    {
        return CreateAction::make()
            ->label(__('capell-layout-builder::sections.button.add_asset'))
            ->color('primary')
            ->successNotificationTitle(__('capell-layout-builder::sections.message.asset_added'))
            ->using(function (array $data, self $livewire): Model {
                throw_if(! isset($data['asset_id']), RuntimeException::class, 'No asset selected');
                throw_if(! $livewire->ownerRecord instanceof Section, RuntimeException::class, 'Owner record is not a section');

                $asset = null;
                $ownerRecord = $livewire->ownerRecord;

                if (count(PlaceableAssets::accepted($data['asset_type'], $data['asset_id'], siteId: null, workspaceId: null)) !== count($data['asset_id'])) {
                    throw ValidationException::withMessages(['mountedActions.0.data.asset_id' => __('capell-layout-builder::message.item_cannot_be_used')]);
                }

                foreach ($data['asset_id'] as $uuid) {
                    $asset = $ownerRecord->assets()->create([
                        'asset_id' => $uuid,
                        'asset_type' => $data['asset_type'],
                        'related_type' => $ownerRecord->getMorphClass(),
                        'related_id' => $ownerRecord->getKey(),
                    ]);
                }

                throw_unless($asset instanceof AssetAttachment, RuntimeException::class, 'Expected content section asset attachment to be created.');

                return $asset;
            });
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getAssetForm(): array
    {
        return [
            MorphToSelect::make('asset')
                ->types(
                    fn (self $livewire) => CapellCore::getAssets()
                        ->map(fn (AssetData $asset): Type => self::getMorphToSelectType($asset, $livewire->ownerRecord))
                        ->toArray(),
                )
                ->modifyKeySelectUsing(fn (Select $select): Select => $select->multiple()),
        ];
    }

    protected static function getMorphToSelectType(AssetData $asset, Model $record): Type
    {
        $assetModel = $asset->model;

        if (! is_subclass_of($assetModel, Model::class)) {
            throw new RuntimeException(sprintf('Asset model [%s] must extend [%s].', $assetModel, Model::class));
        }

        return Type::make($assetModel)
            ->titleAttribute($asset->getTitleKey())
            ->modifyOptionsQueryUsing(
                fn (Builder $query): Builder => self::modifyAssetOptionsQuery($query, $asset, $record),
            )
            ->getOptionLabelFromRecordUsing(
                fn (Model $record): string => match ($record::class) {
                    Page::class => self::getPageOptionLabel($record),
                    default => is_scalar($title = $record->getAttributeValue($asset->getTitleKey())) ? (string) $title : '',
                },
            )
            ->modifyKeySelectUsing(
                function (Select $select) use ($asset, $assetModel): Select {
                    $createOptionUsing = $select->getCreateOptionUsing();

                    $adminAsset = CapellAdmin::getAsset($asset->name);

                    return $select->createOptionForm(
                        fn (Schema $schema): Schema => $adminAsset->formClass::configure(
                            $schema->operation('createOption')->model($assetModel),
                        ),
                    )
                        ->createOptionAction(fn (Action $action): Action => $action->databaseTransaction())
                        ->createOptionUsing(function (Select $component, Schema $schema, array $data) use ($asset, $assetModel, $adminAsset, $createOptionUsing): int|string {
                            Gate::authorize('create', $assetModel);

                            if ($adminAsset->createAction !== null) {
                                $page = $adminAsset->createAction::run($data);
                                $schema->model($page)->saveRelationships();
                            } else {
                                $page = $component->evaluate($createOptionUsing);
                            }

                            Notification::make()
                                ->title(__('capell-layout-builder::sections.message.asset_created_successfully', ['name' => $asset->name]))
                                ->body($page->name)
                                ->send();

                            return $page->getKey();
                        })
                        ->preload()
                        ->searchable();
                },
            );
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyAssetOptionsQuery(Builder $query, AssetData $asset, Model $record): Builder
    {
        return SiteAccess::current()->scope($query)
            ->when(
                $record instanceof $asset->model,
                fn (Builder $query): Builder => $query->whereKeyNot($record->getKey()),
            )
            ->whereDoesntHave(
                'assetRelations',
                fn (Builder $query): Builder => self::applyExistingAssetRelationFilter($query, $record),
            )
            ->when(
                $asset->model === Page::class,
                self::applyPageAssetOptionsQuery(...),
            )
            ->when(
                in_array(NestedSet::class, class_uses_recursive($asset->model), true),
                fn (Builder $query): Builder => $query->defaultOrder(),
            );
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyExistingAssetRelationFilter(Builder $query, Model $record): Builder
    {
        return $query
            ->where('related_type', $record->getMorphClass())
            ->where('related_id', $record->getKey());
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyPageAssetOptionsQuery(Builder $query, bool $isPageAsset = true): Builder
    {
        return $query
            ->with([
                'ancestors',
                'site',
            ])
            ->whereHas('blueprint', self::applySelectablePageTypeQuery(...))
            ->orderBy('site_id');
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applySelectablePageTypeQuery(Builder $query): Builder
    {
        return $query->where(self::applyNonSystemBlueprintGroupQuery(...));
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyNonSystemBlueprintGroupQuery(Builder $query): Builder
    {
        return $query
            ->where('group', '!=', BlueprintGroupEnum::System->value)
            ->orWhereNull('group');
    }

    protected static function getPageOptionLabel(Pageable $page): string
    {
        $label = ($page->site->name ?? '') . ' » ';

        if ($page instanceof Page) {
            $ancestors = $page->ancestors()->get();

            if ($ancestors->isNotEmpty()) {
                $label .= $ancestors->pluck('name')
                    ->map(fn (string $name): string => Str::limit($name, 30))
                    ->implode(' » ')
                    . ' » ';
            }
        }

        return $label . Str::limit($page->name, 40);
    }
}
