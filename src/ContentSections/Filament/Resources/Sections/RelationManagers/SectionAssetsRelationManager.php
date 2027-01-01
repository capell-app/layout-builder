<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Resources\Sections\RelationManagers;

use Capell\Admin\Actions\GetAssetResourceUrlAction;
use Capell\Admin\Filament\Components\Tables\Columns\MediaLibraryImageColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Concerns\HasRelationManagerBadge;
use Capell\ContentSections\Bridges\PublishingStudio\SectionWorkspaceBridge;
use Capell\ContentSections\Filament\Concerns\HasAssetsRelationManager;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionReview;
use Capell\Core\Data\AssetData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\LayoutBuilder\Support\ContentRights\OtherSites;
use Filament\Actions\DeleteBulkAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Override;

class SectionAssetsRelationManager extends RelationManager
{
    use HasAssetsRelationManager;
    use HasRelationManagerBadge;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string $relationship = 'assets';

    #[Override]
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('capell-admin::tab.assets');
    }

    /**
     * Asked on every request, so a list opened before its draft went to review can no longer change what was sent, nor
     * one opened before a page that shows the section went live.
     */
    #[Override]
    public function isReadOnly(): bool
    {
        $section = $this->getOwnerRecord();

        return parent::isReadOnly()
            || ! SectionWorkspaceBridge::takesChanges($section)
            || ($section instanceof Section && SectionReview::isNeeded(auth()->user(), $section));
    }

    #[Override]
    public function form(Schema $configurator): Schema
    {
        return $configurator->components(static::getAssetForm())->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => self::applyTableQuery($query)->afterQuery(function (mixed $rows): void {
                // The rights to each row are those to this section, so they are asked once.
                OtherSites::rows([$section = $this->getOwnerRecord()]);

                foreach (is_iterable($rows) ? $rows : [] as $row) {
                    if ($row instanceof AssetAttachment) {
                        $row->setRelation('related', $section);
                    }
                }
            }))
            ->description(__('capell-admin::generic.content_assets_description'))
            ->columns([
                TextColumn::make('asset_id')
                    ->label(__('capell-layout-builder::table.id'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable(query: self::applyAssetIdSearch(...)),
                NameColumn::make('asset.name'),
                MediaLibraryImageColumn::make('asset.image')
                    ->label(__('capell-admin::table.image'))
                    ->collection('image')
                    ->autoEagerLoadRelation(false),
                TextColumn::make('asset_type')
                    ->label(__('capell-admin::table.type'))
                    ->width(0)
                    ->badge(),
            ])
            ->recordUrl(
                fn (AssetAttachment $record): ?string => GetAssetResourceUrlAction::run($record->asset_type, $record->asset),
            )
            ->filters([
                SelectFilter::make('asset_type')
                    ->label(__('capell-admin::form.asset_type'))
                    ->options(
                        fn (): array => CapellCore::getAssets()
                            ->mapWithKeys(
                                static fn (AssetData $asset): array => [$asset->getKey() => $asset->getLabel()],
                            )
                            ->all(),
                    ),
                SelectFilter::make('blueprint_id')
                    ->label(__('capell-layout-builder::sections.form.blueprint'))
                    ->options(fn (): array => Section::getTypes()),
            ])
            ->headerActions([
                self::createResourcesAction(),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->modalHeading(__('capell-layout-builder::sections.section_asset.delete_modal.heading'))
                    ->modalDescription(__('capell-layout-builder::sections.section_asset.delete_modal.description')),
            ]);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyAssetIdSearch(Builder $query, string $search): Builder
    {
        return $query->where('asset_id', $search);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyTableQuery(Builder $query): Builder
    {
        return $query->with([
            'asset' => self::applyAssetMorphRelations(...),
        ]);
    }

    /** @param Relation<*, *, *> $morphTo */
    protected static function applyAssetMorphRelations(Relation $morphTo): void
    {
        if ($morphTo instanceof MorphTo) {
            $morphTo->morphWith(self::assetMorphRelations());
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function assetMorphRelations(): array
    {
        $relations = [];

        foreach (CapellCore::getAssets() as $asset) {
            $relations[$asset->model] = method_exists($asset->model, 'getMorphRelations')
                ? $asset->model::getMorphRelations()
                : [];
        }

        return $relations;
    }
}
