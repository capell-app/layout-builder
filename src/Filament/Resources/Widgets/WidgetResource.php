<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Widgets;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\CreateWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Filament\Resources\Widgets\RelationManagers\WidgetAssetsRelationManager;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Tables\WidgetsTable;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Override;

class WidgetResource extends Resource implements DeclaresListKit
{
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static ?string $slug = 'layout-builder/widgets';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = true;

    protected static string $formConfigurator = WidgetForm::class;

    protected static string $tableConfigurator = WidgetsTable::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::PuzzlePiece;

    protected static ?int $navigationSort = 2;

    #[Override]
    public static function form(Schema $configurator): Schema
    {
        return static::getFormConfigurator()::configure($configurator);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return ListKit::collapsibleFilters(static::getTableConfigurator()::configure($table))
            ->extraAttributes(['data-tour-id' => 'welcome-tour-layout-builder-widgets']);
    }

    public static function getResourceType(): ConfiguratorTypeEnum
    {
        return ConfiguratorTypeEnum::Widget;
    }

    /**
     * @return class-string<Widget>
     */
    #[Override]
    public static function getModel(): string
    {
        return Widget::class;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-layout-builder::navigation.widgets'));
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
    public static function getPluralModelLabel(): string
    {
        return __('capell-layout-builder::model_labels.widgets');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return __('capell-layout-builder::model_labels.widget');
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-layout-builder.resources.widget.icon', static::$navigationIcon);
    }

    #[Override]
    public static function getActiveNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-layout-builder.resources.widget.active_icon', static::$activeNavigationIcon);
    }

    /** Reached from the Layouts list header and global search, so it has no sidebar item of its own. */
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    #[Override]
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'key', 'translations.title', 'component', 'view_file'];
    }

    /**
     * @param  Model&Widget  $record
     * @return array|string[]
     */
    #[Override]
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        $details = [];

        if ($record->title !== null && $record->title !== '') {
            $details[__('capell-admin::generic.title')] = $record->title;
        }

        return $details;
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * The widgets the list shows: deleted widgets stay hidden until the trashed filter is used.
     *
     * @return Builder<Widget>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        /** @var Builder<Widget> */
        return static::getEloquentQuery()
            ->setEagerLoads([])
            ->whereNull((new Widget)->qualifyColumn('deleted_at'));
    }

    #[Override]
    public static function listKitTiles(): array
    {
        $tiles = [
            ListKitTile::make('all')
                ->label(__('capell-layout-builder::list_kit.all_widgets'))
                ->icon('heroicon-o-puzzle-piece'),
            ListKitTile::make('disabled')
                ->label(__('capell-admin::form.disabled'))
                ->icon('heroicon-o-eye-slash')
                ->color('danger')
                ->query(fn (Builder $query): Builder => $query->where((new Widget)->qualifyColumn('status'), false))
                ->filters(['status' => ['value' => '0']]),
        ];

        // Only an actor who can see every layout gets a true unused count; the tile set also keys the cache.
        if (WidgetsTable::hasAuthoritativeLayoutUsage()) {
            $tiles[] = ListKitTile::make('unused')
                ->label(__('capell-layout-builder::table.widget_usage_unused'))
                ->icon('heroicon-o-archive-box')
                ->color('warning')
                ->query(fn (Builder $query): Builder => WidgetsTable::applyUnusedFilter($query))
                ->filters(['unused' => ['isActive' => true]]);
        }

        return $tiles;
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    /**
     * @return list<class-string<RelationManager>>
     */
    #[Override]
    public static function getRelations(): array
    {
        return [WidgetAssetsRelationManager::class];
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListWidgets::route('/'),
            'edit' => EditWidget::route('/{record}/edit'),
            'create' => CreateWidget::route('/create'),
        ];
    }
}
