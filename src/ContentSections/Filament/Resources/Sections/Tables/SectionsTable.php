<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Resources\Sections\Tables;

use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Actions\ReplicateAction;
use Capell\Admin\Filament\Components\Tables\Columns\BadgeableColumn;
use Capell\Admin\Filament\Components\Tables\Columns\BlueprintColumn;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\LanguagesColumn;
use Capell\Admin\Filament\Components\Tables\Columns\MediaLibraryImageColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PageNameColumn;
use Capell\Admin\Filament\Components\Tables\Columns\SiteColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\MediaScope;
use Capell\ContentSections\Actions\BuildSectionUsageSummaryAction;
use Capell\ContentSections\Actions\ReplicateContentAction;
use Capell\ContentSections\Data\SectionUsageSummaryData;
use Capell\ContentSections\Enums\LayoutTypeEnum;
use Capell\ContentSections\Enums\ResourceEnum;
use Capell\ContentSections\Filament\Components\Tables\Columns\Content\ContentNameColumn;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionSiteScope;
use Capell\ContentSections\Support\SectionUsageScope;
use Capell\ContentSections\Support\SectionUsageWarnings;
use Capell\Core\Enums\PublishStatusEnum;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Database\TextKey;
use Capell\Core\Support\TableName;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\ContentRights\OtherSites;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Override;

class SectionsTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        return ListKit::collapsibleFilters($table)
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query
                    ->tap(fn (Builder $query): Builder => SectionSiteScope::applyForCurrentActor($query, TableName::resolve('sections') . '.site_id'))
                    ->with([
                        'ancestors',
                        'blueprint',
                        'creator',
                        'editor',
                        'image',
                        'linkedPage',
                        'parent.blueprint',
                        'site',
                        'translation.language',
                        'translations.language',
                    ])
                    ->withCount([
                        'children',
                        'assets',
                    ])
                    ->tap(self::withUsageCounts(...))
                    ->withoutGlobalScopes([
                        SoftDeletingScope::class,
                    ])
                    ->afterQuery(OtherSites::rows(...)),
            )
            ->defaultSort('updated_at', 'desc')
            ->columns(static::getTableColumns())
            ->filters(static::getTableFilters())
            ->emptyStateHeading(__('capell-layout-builder::sections.table.sections_empty_heading'))
            ->emptyStateDescription(__('capell-layout-builder::sections.table.sections_empty_description'))
            ->columnManagerColumns(3)
            ->recordActions([
                EditAction::make('edit'),
                ActionGroup::make([
                    ReplicateAction::make('replicate')
                        ->replicaModelAction(ReplicateContentAction::class),
                    DeleteAction::make('delete')
                        ->modalHeading(__('capell-layout-builder::sections.section.delete_modal.heading'))
                        ->modalDescription(fn (Section $record): HtmlString => SectionUsageWarnings::modalDescription(
                            $record,
                            'capell-layout-builder::sections.section.delete_modal.description',
                        )),
                ])
                    ->color('gray'),
            ])
            ->toolbarActions([
                DeleteBulkAction::make('delete')
                    ->authorizeIndividualRecords('delete')
                    ->modalHeading(__('capell-layout-builder::sections.section.delete_bulk_modal.heading'))
                    ->modalDescription(fn (EloquentCollection $records): HtmlString => self::bulkUsageDescription(
                        $records,
                        'capell-layout-builder::sections.section.delete_bulk_modal.description',
                    )),
                RestoreBulkAction::make('restore')
                    ->authorizeIndividualRecords('restore'),
                ForceDeleteBulkAction::make('forceDelete')
                    ->authorizeIndividualRecords('forceDelete')
                    ->modalHeading(__('capell-layout-builder::sections.section.force_delete_bulk_modal.heading'))
                    ->modalDescription(fn (EloquentCollection $records): HtmlString => self::bulkUsageDescription(
                        $records,
                        'capell-layout-builder::sections.section.force_delete_bulk_modal.description',
                    )),
            ])
            ->recordClasses(fn (Section $record): ?string => match (true) {
                (bool) $record->deleted_at => 'table-row-warning',
                default => null,
            });
    }

    public static function getSiteId(HasTable $livewire): int|string|null
    {
        return match (true) {
            $livewire instanceof ListRecords => $livewire->activeTab,
            default => $livewire->getTableFilterState('filter')['site_id'] ?? null,
        };
    }

    /**
     * Sections saved as a draft and not yet published.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyDraftFilter(Builder $query): Builder
    {
        /** @var Builder<Model> $drafts */
        $drafts = $query->scopes('draft');

        return $drafts;
    }

    /**
     * Sections that the "Used in" column counts as not used: no attachment and no placed widget.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyUnusedFilter(Builder $query): Builder
    {
        /** @var Builder<Section> $sections */
        $sections = $query;

        return $query
            /** @phpstan-ignore-next-line Eloquent accepts a query builder as a subquery column; its stubs do not say so. */
            ->where(self::attachmentUsageCountSubquery($sections), '=', 0)
            /** @phpstan-ignore-next-line Same subquery column. */
            ->where(self::widgetUsageCountSubquery($sections), '=', 0);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableColumns(): array
    {
        return [
            IdentifierColumn::make('id'),
            ContentNameColumn::make('name'),
            TextColumn::make('publish_status')
                ->label(__('capell-layout-builder::sections.table.publish_status'))
                ->badge()
                ->alignCenter()
                ->toggleable()
                ->getStateUsing(fn (Section $record): PublishStatusEnum => PublishStatusEnum::fromModel($record)),
            TextColumn::make('used_in')
                ->label(__('capell-layout-builder::sections.table.used_in'))
                ->badge()
                ->alignCenter()
                ->toggleable()
                ->tooltip(__('capell-layout-builder::sections.table.used_in_tooltip'))
                ->getStateUsing(fn (Section $record): int => self::numeric($record->getAttribute('attachment_usage_count'))
                    + self::numeric($record->getAttribute('widget_usage_count')))
                ->color(fn (int $state): string => $state === 0 ? 'gray' : 'success')
                ->formatStateUsing(fn (int $state): string => $state === 0
                    ? __('capell-layout-builder::sections.table.used_in_none')
                    : (string) $state)
                ->action(self::usageBreakdownAction()),
            DateColumn::make('updated_at'),
            TextColumn::make('translation.title')
                ->label(__('capell-admin::table.title'))
                ->searchable()
                ->html()
                ->toggleable(isToggledHiddenByDefault: true),
            LanguagesColumn::make('translations.language'),
            TextColumn::make('parent.name')
                ->label(__('capell-admin::table.parent'))
                ->searchable()
                ->sortable(query: self::applyParentSort(...))
                ->limit(60)
                ->toggleable(isToggledHiddenByDefault: true)
                ->linkRecord(),
            PageNameColumn::make('linkedPage.name')
                ->label(__('capell-admin::table.page'))
                // Filament cannot search this JSON morph column reliably; keep it display-only.
                ->searchable(false)
                ->withParents()
                ->toggleable(isToggledHiddenByDefault: true),
            BlueprintColumn::make('blueprint.name'),
            MediaLibraryImageColumn::make('image')
                ->label(__('capell-admin::table.image'))
                ->collection('image')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('children_count')
                ->label(__('capell-layout-builder::sections.table.children'))
                ->alignCenter()
                ->numeric()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true)
                ->color('primary')
                ->url(function (Section $record, int $state): ?string {
                    if ($state === 0) {
                        return null;
                    }

                    /** @var class-string<resource> $resource */
                    $resource = AdminSurfaceLookup::resource(ResourceEnum::Section);

                    return $resource::getUrl(
                        'index',
                        ['filters' => ['filter' => ['parent_id' => $record->id]]],
                    );
                }),
            BadgeableColumn::make('assets_count')
                ->label(__('capell-layout-builder::sections.table.assets'))
                ->tooltip(__('capell-layout-builder::sections.table.assets_tooltip'))
                ->alignCenter()
                ->numeric()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true)
                ->separator('')
                ->formatStateUsing(fn (Section $record): int => (int) $record->assets_count),
            SiteColumn::make('site.name')
                ->hidden(
                    fn (HasTable $livewire): bool => ($livewire instanceof ListRecords && $livewire->activeTab !== null && $livewire->activeTab !== '')
                        || ($livewire->getTableFilterState('filter')['site_id'] ?? null) !== null && $livewire->getTableFilterState('filter')['site_id'] !== '',
                ),
            DateColumn::make('visible_from')
                ->label(__('capell-layout-builder::sections.table.visible_from'))
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('visible_until')
                ->label(__('capell-layout-builder::sections.table.visible_until'))
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('created_at')
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('deleted_at'),
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableFilters(): array
    {
        return [
            SelectFilter::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->options(function (): array {
                    /** @var class-string<Site> $model */
                    $model = Site::class;

                    return $model::query()
                        ->tap(fn (Builder $query): Builder => SectionSiteScope::applySiteOptionsForCurrentActor($query))
                        ->ordered()
                        ->pluck('name', 'id')
                        ->prepend(__('capell-admin::generic.none'), 0)
                        ->toArray();
                })
                ->modifyQueryUsing(
                    self::applySiteFilter(...),
                ),

            SelectFilter::make('blueprint_id')
                ->label(__('capell-layout-builder::sections.form.blueprint'))
                ->relationship(
                    name: 'blueprint',
                    titleAttribute: 'name',
                    /** @param Builder<Blueprint> $query */
                    modifyQueryUsing: fn (Builder $query): Builder => $query->where(
                        'type',
                        LayoutTypeEnum::Section->value,
                    )
                        ->enabled(),
                ),

            Filter::make('filter')
                ->columnSpan(['default' => 1, 'md' => 3])
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    Select::make('language_id')
                        ->label(__('capell-admin::table.language'))
                        ->options(function (HasTable $livewire): array {
                            $siteId = static::getSiteId($livewire);

                            /* @var class-string<\Capell\Core\Models\Language> $model */
                            $model = Language::class;

                            return $model::query()->when(
                                $siteId,
                                fn (Builder $query, int|string $siteId): Builder => self::applyLanguageSiteFilter($query, (int) $siteId),
                            )
                                ->ordered()
                                ->pluck('name', 'id')
                                ->toArray();
                        }),

                    Select::make('parent_id')
                        ->label(__('capell-admin::form.parent'))
                        ->allowHtml()
                        ->searchable()
                        ->options(fn (HasTable $livewire, Get $get): array => static::parentSectionOptions(
                            siteId: static::getSiteId($livewire),
                            languageId: filled($get('language_id')) ? (int) $get('language_id') : null,
                        ))
                        ->getSearchResultsUsing(fn (string $search, HasTable $livewire, Get $get): array => static::parentSectionOptions(
                            siteId: static::getSiteId($livewire),
                            languageId: filled($get('language_id')) ? (int) $get('language_id') : null,
                            search: $search,
                        ))
                        ->getOptionLabelUsing(fn (mixed $value, HasTable $livewire, Get $get): string => static::parentSectionOptions(
                            siteId: static::getSiteId($livewire),
                            languageId: filled($get('language_id')) ? (int) $get('language_id') : null,
                            selectedId: filled($value) ? (int) $value : null,
                        )[(int) $value] ?? ''),
                ])
                ->query(self::applyFilterQuery(...))
                ->indicateUsing(function (array $data): array {
                    $indicators = [];

                    if (isset($data['language_id']) && $data['language_id'] !== '') {
                        /** @var class-string<Language> $model */
                        $model = Language::class;

                        $indicators['language_id'] = __(
                            'capell-admin::filter.language',
                            ['search' => $model::query()->find((int) $data['language_id'], ['name'])?->name],
                        );
                    }

                    if (isset($data['parent_id']) && $data['parent_id'] !== '') {
                        /** @var class-string<Section> $model */
                        $model = Section::class;

                        $indicators['parent_id'] = __(
                            'capell-admin::filter.parent',
                            [
                                'search' => SectionSiteScope::applyForCurrentActor($model::query()->select(TableName::resolve('sections') . '.name'), TableName::resolve('sections') . '.site_id')
                                    ->firstWhere('id', (int) $data['parent_id'])
                                    ?->name,
                            ],
                        );
                    }

                    return $indicators;
                }),

            SelectFilter::make('publish_status')
                ->label(__('capell-layout-builder::sections.table.publish_status'))
                ->placeholder(__('capell-admin::generic.all'))
                ->options([
                    'published' => __('capell-admin::generic.published'),
                    'unpublished' => __('capell-admin::generic.unpublished'),
                    'expired' => __('capell-admin::generic.expired'),
                    'draft' => __('capell-layout-builder::sections.table.drafts'),
                ])
                ->query(fn (Builder $query, array $state): Builder => match ($state['value'] ?? null) {
                    'draft' => self::applyDraftFilter($query),
                    'published' => $query->publishedDate(),
                    'unpublished' => $query->pending(),
                    'expired' => $query->expired(),
                    default => $query,
                }),

            Filter::make('unused')
                ->label(__('capell-layout-builder::sections.table.unused'))
                ->toggle()
                ->visible(SectionUsageScope::isGlobalActor(...))
                ->query(self::applyUnusedFilter(...)),

            TrashedFilter::make(),
        ];
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<array-key, mixed>  $state
     * @return Builder<Model>
     */
    protected static function applySiteFilter(Builder $query, array $state): Builder
    {
        return $query
            ->when(
                $state['value'],
                fn (Builder $query, int|string $siteId): Builder => $query->where('site_id', (int) $siteId),
            )
            ->when(
                $state['value'] === 0,
                fn (Builder $query): Builder => $query->whereNull('site_id'),
            );
    }

    /**
     * @param  Builder<Section>  $query
     * @param  array<array-key, mixed>  $data
     */
    protected static function applyFilterQuery(Builder $query, array $data): void
    {
        $query
            ->when(
                $data['language_id'] ?? null,
                fn (Builder $query): Builder => self::applyParentLanguageFilter($query, (int) $data['language_id']),
            )
            ->when(
                $data['parent_id'] ?? null,
                fn (Builder $query): Builder => $query->where('parent_id', $data['parent_id']),
            );
    }

    /**
     * @param  Builder<Language>  $query
     * @return Builder<Language>
     */
    protected static function applyLanguageSiteFilter(Builder $query, int $siteId): Builder
    {
        return $query->whereHas(
            'sites',
            fn (BuilderContract $query): BuilderContract => $query->where(TableName::resolve('sites') . '.id', $siteId),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function parentSectionOptions(
        null|int|string $siteId,
        ?int $languageId,
        ?string $search = null,
        ?int $selectedId = null,
    ): array {
        /** @var class-string<Section> $model */
        $model = Section::class;

        $sections = $model::query()
            ->with([
                'ancestors.blueprint',
                'site',
                'ancestors',
                'blueprint',
            ])
            ->tap(fn (Builder $query): Builder => SectionSiteScope::applyForCurrentActor($query, TableName::resolve('sections') . '.site_id'))
            ->whereHas('children')
            ->whereHas('blueprint', self::applyEnabledBlueprintFilter(...))
            ->when($siteId, fn (Builder $query): Builder => $query->where(TableName::resolve('sections') . '.site_id', (int) $siteId))
            ->when($siteId === 0 || $siteId === '0', fn (Builder $query): Builder => $query->whereNull(TableName::resolve('sections') . '.site_id'))
            ->when(
                $languageId !== null,
                fn (Builder $query): Builder => self::applyParentLanguageFilter($query, (int) $languageId),
            )
            ->when(
                $search !== null && $search !== '',
                fn (Builder $query): Builder => self::applyParentSearchFilter($query, (string) $search),
            )
            ->when($selectedId !== null, fn (Builder $query): Builder => $query->whereKey($selectedId))
            ->orderBy('site_id')
            ->orderBy('_lft')
            ->limit($selectedId === null ? 50 : 1)
            ->get();

        return $sections
            ->mapWithKeys(fn (Section $section): array => [
                $section->id => static::formatParentSectionOption($section, $siteId),
            ])
            ->all();
    }

    protected static function applyEnabledBlueprintFilter(BuilderContract $query): BuilderContract
    {
        return $query->enabled();
    }

    /**
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    protected static function applyParentLanguageFilter(Builder $query, int $languageId): Builder
    {
        return $query->whereHas(
            'translations',
            fn (BuilderContract $query): BuilderContract => $query->where(TableName::resolve('translations') . '.language_id', $languageId),
        );
    }

    /**
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    protected static function applyParentSearchFilter(Builder $query, string $search): Builder
    {
        return $query->where(
            fn (Builder $query): Builder => $query
                ->whereLike('name', '%' . $search . '%')
                ->orWhereHas(
                    'translations',
                    fn (BuilderContract $query): BuilderContract => $query->whereLike('title', '%' . $search . '%'),
                ),
        );
    }

    protected static function formatParentSectionOption(Section $section, null|int|string $siteId): string
    {
        $label = '';

        if (($siteId === null || (int) $siteId === 0) && $section->site !== null) {
            $label .= e($section->site->name) . ' &raquo; ';
        }

        $visibleAncestors = $section->ancestors
            ->filter(fn (Section $ancestor): bool => SectionSiteScope::actorCanUseSection(auth()->user(), $ancestor));

        if ($visibleAncestors->isNotEmpty()) {
            $label .= $visibleAncestors->pluck('name')
                ->map(fn (string $item): string => e(Str::limit($item, 30)))
                ->implode(' &raquo; ')
                . ' &raquo; ';
        }

        return $label . e(Str::limit($section->name, 40));
    }

    /**
     * Adds two bounded, actor-scoped correlated-subquery columns to the list query
     * (one query for the whole page, not one per row) so the "Used in" column never
     * issues per-record usage lookups. Detail is only computed per-record, on demand,
     * by {@see BuildSectionUsageSummaryAction} when a single count is opened.
     *
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    protected static function withUsageCounts(Builder $query): Builder
    {
        // withCount() above already established a base `sections.*` select; append
        // rather than replace it so the children/assets aggregate columns survive.
        return $query
            ->selectSub(self::attachmentUsageCountSubquery($query), 'attachment_usage_count')
            ->selectSub(self::widgetUsageCountSubquery($query), 'widget_usage_count');
    }

    /** @param  Builder<Section>  $query */
    protected static function attachmentUsageCountSubquery(Builder $query): QueryBuilder
    {
        $attachments = new AssetAttachment;

        return MediaScope::applyAssetAttachmentsForCurrentActor(
            TextKey::whereMatches(
                AssetAttachment::query()
                    ->selectRaw('COUNT(*)')
                    ->where($attachments->qualifyColumn('asset_type'), $query->getModel()->getMorphClass()),
                $attachments->qualifyColumn('asset_id'),
                $query->getModel()->qualifyColumn($query->getModel()->getKeyName()),
            ),
        )->toBase();
    }

    /** @param  Builder<Section>  $query */
    protected static function widgetUsageCountSubquery(Builder $query): QueryBuilder
    {
        $widgetAssets = new WidgetAsset;

        return SectionUsageScope::applyPlacedForCurrentActor(
            TextKey::whereMatches(
                WidgetAsset::query()
                    ->selectRaw('COUNT(*)')
                    ->where($widgetAssets->qualifyColumn('asset_type'), $query->getModel()->getMorphClass()),
                $widgetAssets->qualifyColumn('asset_id'),
                $query->getModel()->qualifyColumn($query->getModel()->getKeyName()),
            ),
        )->toBase();
    }

    protected static function usageBreakdownAction(): Action
    {
        return Action::make('usage')
            ->label(__('capell-layout-builder::sections.heading.usage_breakdown'))
            ->modalHeading(fn (Section $record): string => __('capell-layout-builder::sections.heading.usage_breakdown') . ': ' . $record->name)
            ->modalContent(fn (Section $record): View => view(
                'capell-content-sections::filament.sections.usage-breakdown',
                ['usage' => BuildSectionUsageSummaryAction::run($record)],
            ))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-layout-builder::sections.button.close'));
    }

    /**
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    protected static function applyParentSort(Builder $query, string $direction): Builder
    {
        $section = $query->getModel();

        // A section's parent is a section as well, so the parent's row needs a name of its own here.
        return $query->orderBy(
            $section->newQueryWithoutScopes()
                ->from($section->getTable(), 'parent_section')
                ->select('parent_section.name')
                ->whereColumn('parent_section.id', $section->qualifyColumn('parent_id'))
                ->limit(1),
            $direction === 'desc' ? 'desc' : 'asc',
        );
    }

    /**
     * @param  EloquentCollection<int, Section>  $records
     */
    protected static function bulkUsageDescription(EloquentCollection $records, string $consequenceKey): HtmlString
    {
        /** @var SectionUsageSummaryData $usage */
        $usage = $records->reduce(
            fn (SectionUsageSummaryData $carry, Section $section): SectionUsageSummaryData => self::mergeUsage(
                $carry,
                BuildSectionUsageSummaryAction::run($section),
            ),
            SectionUsageSummaryData::blank(),
        );

        return SectionUsageWarnings::describe($usage, $consequenceKey, alwaysDescribeConsequence: true);
    }

    private static function numeric(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function mergeUsage(SectionUsageSummaryData $carry, SectionUsageSummaryData $next): SectionUsageSummaryData
    {
        return new SectionUsageSummaryData(
            attachmentCount: $carry->attachmentCount + $next->attachmentCount,
            widgetCount: $carry->widgetCount + $next->widgetCount,
            isAuthoritative: $carry->isAuthoritative && $next->isAuthoritative,
            destinations: [...$carry->destinations, ...$next->destinations],
        );
    }
}
