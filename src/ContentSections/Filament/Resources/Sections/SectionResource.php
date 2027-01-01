<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Resources\Sections;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\ContentSections\Bridges\PublishingStudio\SectionWorkspaceBridge;
use Capell\ContentSections\Enums\ConfiguratorTypeEnum;
use Capell\ContentSections\Enums\LayoutTypeEnum;
use Capell\ContentSections\Filament\Resources\Sections\Pages\CreateSection;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Filament\Resources\Sections\RelationManagers\SectionAssetsRelationManager;
use Capell\ContentSections\Filament\Resources\Sections\Schemas\SectionForm;
use Capell\ContentSections\Filament\Resources\Sections\Tables\SectionsTable;
use Capell\ContentSections\Filament\Resources\Sections\Widgets\SectionAlertsWidget;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Providers\ContentSectionsServiceProvider;
use Capell\ContentSections\Support\SectionSiteScope;
use Capell\ContentSections\Support\SectionUsageScope;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\HtmlString;
use Override;

class SectionResource extends Resource implements DeclaresListKit
{
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static ?string $slug = 'layout-builder/sections';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = true;

    protected static string $formConfigurator = SectionForm::class;

    protected static string $tableConfigurator = SectionsTable::class;

    protected static ?int $navigationSort = 5;

    #[Override]
    public static function form(Schema $configurator): Schema
    {
        return static::getFormConfigurator()::configure($configurator);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return static::getTableConfigurator()::configure($table);
    }

    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return CapellCore::getPackage(ContentSectionsServiceProvider::$packageName)->isInstalled();
    }

    public static function getResourceType(): ConfiguratorTypeEnum
    {
        return ConfiguratorTypeEnum::Section;
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return SectionSiteScope::applyForCurrentActor(
            parent::getEloquentQuery()->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]),
            TableName::resolve('sections') . '.site_id',
        );
    }

    /** A draft is hidden from every list outside its workspace, so its own address is looked up separately. */
    #[Override]
    public static function resolveRecordRouteBinding(int|string $key, ?Closure $modifyQuery = null): ?Model
    {
        return parent::resolveRecordRouteBinding($key, $modifyQuery)
            ?? SectionWorkspaceBridge::openDraftByKey(static::getEloquentQuery(), $key, auth()->user());
    }

    /**
     * The sections the list shows: deleted sections stay hidden until the trashed filter is used.
     *
     * @return Builder<Section>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        /** @var Builder<Section> */
        return static::getEloquentQuery()
            ->setEagerLoads([])
            ->whereNull(TableName::resolve('sections') . '.deleted_at');
    }

    #[Override]
    public static function listKitTiles(): array
    {
        $tiles = [
            ListKitTile::make('all')
                ->label(__('capell-layout-builder::sections.table.all_sections'))
                ->icon('heroicon-o-rectangle-group'),
            ListKitTile::make('draft')
                ->label(__('capell-layout-builder::sections.table.drafts'))
                ->icon('heroicon-o-pencil-square')
                ->color('info')
                ->query(fn (Builder $query): Builder => SectionsTable::applyDraftFilter($query))
                ->filters(['publish_status' => ['value' => 'draft']]),
        ];

        // Usage is counted only where the actor can see it, so only an actor who sees every site gets a true unused count.
        if (SectionUsageScope::isGlobalActor()) {
            $tiles[] = ListKitTile::make('unused')
                ->label(__('capell-layout-builder::sections.table.unused'))
                ->icon('heroicon-o-archive-box')
                ->color('warning')
                ->query(fn (Builder $query): Builder => SectionsTable::applyUnusedFilter($query))
                ->filters(['unused' => ['isActive' => true]]);
        }

        return $tiles;
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    #[Override]
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'translations.title'];
    }

    #[Override]
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return SectionSiteScope::applyForCurrentActor(parent::getGlobalSearchEloquentQuery(), TableName::resolve('sections') . '.site_id')
            ->with([
                'site:id,name,default',
                'blueprint:id,name',
                'ancestors',
            ]);
    }

    /** @return array<string, string> */
    #[Override]
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Section) {
            return [];
        }

        $details = [];

        if ($record->title !== $record->name) {
            $details[(string) __('capell-admin::generic.title')] = (string) $record->title;
        }

        if (($breadcrumb = self::buildGlobalSearchBreadcrumbs($record)) instanceof HtmlString) {
            $details[(string) __('capell-admin::generic.breadcrumbs')] = $breadcrumb->toHtml();
        }

        return $details;
    }

    /**
     * @return class-string<Section>
     */
    #[Override]
    public static function getModel(): string
    {
        return Section::class;
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Design;
    }

    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return null;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-layout-builder::sections.navigation.sections'));
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListSections::route('/'),
            'create' => CreateSection::route('/create'),
            'edit' => EditSection::route('/{record}/edit'),
        ];
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return CapellCore::getAsset(LayoutTypeEnum::Section->name)->getIcon();
    }

    #[Override]
    public static function getActiveNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return CapellCore::getAsset(LayoutTypeEnum::Section->name)->getActiveIcon();
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return __('capell-layout-builder::sections.model_labels.section');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-layout-builder::sections.model_labels.sections');
    }

    #[Override]
    public static function getRelations(): array
    {
        return [
            SectionAssetsRelationManager::class,
        ];
    }

    /** @return array<class-string<Widget>> */
    #[Override]
    public static function getWidgets(): array
    {
        return [
            SectionAlertsWidget::class,
        ];
    }

    private static function buildGlobalSearchBreadcrumbs(Section $record): ?HtmlString
    {
        $breadcrumbs = [];

        if ($record->site !== null && ! $record->site->default) {
            $breadcrumbs[] = e($record->site->name);
        }

        if ($record->ancestors->isNotEmpty()) {
            $breadcrumbs[] = $record->ancestors->pluck('name')->map(fn (string $name): string => e($name))->implode(' &raquo; ');
        }

        if (filled($breadcrumbs)) {
            return new HtmlString(implode(' &raquo; ', $breadcrumbs));
        }

        return null;
    }
}
