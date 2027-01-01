<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\LayoutPresets;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Support\SiteScope;
use Capell\LayoutBuilder\Enums\LayoutPresetMode;
use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\Pages\ListLayoutPresets;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Override;

final class LayoutPresetResource extends Resource
{
    protected static ?string $slug = 'layout-builder/presets';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    #[Override]
    public static function getModel(): string
    {
        return LayoutPreset::class;
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->schema([]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('capell-layout-builder::table.name'))->searchable()->sortable(),
                TextColumn::make('mode')
                    ->label(__('capell-layout-builder::table.preset_mode'))
                    ->badge()
                    ->formatStateUsing(fn (LayoutPresetMode $state): string => __('capell-layout-builder::generic.preset_mode_' . $state->value)),
                // The category is the key of the section it was saved from, so it is read as words and kept out of the way.
                TextColumn::make('category')
                    ->label(__('capell-layout-builder::table.preset_category'))
                    ->formatStateUsing(fn (string $state): string => Str::headline($state))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('revision')->label(__('capell-layout-builder::table.revision'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('usages_count')->counts('usages')->label(__('capell-layout-builder::table.usage_count'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')->label(__('capell-layout-builder::table.updated_at'))->since()->sortable(),
            ])
            ->recordActions([
                Action::make('rename')
                    ->label(__('capell-layout-builder::generic.rename_layout_preset'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize('update')
                    ->fillForm(fn (LayoutPreset $record): array => ['name' => $record->name])
                    ->schema([
                        TextInput::make('name')
                            ->label(__('capell-layout-builder::table.name'))
                            ->required()
                            ->maxLength(255),
                    ])
                    ->action(function (LayoutPreset $record, array $data): void {
                        $record->update(['name' => $data['name']]);
                    }),
                DeleteAction::make()
                    ->authorize('delete')
                    ->modalDescription(__('capell-layout-builder::generic.delete_layout_preset_description'))
                    ->before(function (DeleteAction $action, LayoutPreset $record): void {
                        // Deleting cascades to the usage links, which would silently unsync every layout using it.
                        $uses = $record->mode === LayoutPresetMode::Linked ? $record->usages()->count() : 0;
                        if ($uses === 0) {
                            return;
                        }

                        Notification::make()
                            ->warning()
                            ->title(__('capell-layout-builder::generic.layout_preset_in_use'))
                            ->body(trans_choice('capell-layout-builder::generic.layout_preset_in_use_body', $uses, ['count' => $uses]))
                            ->send();

                        $action->halt();
                    }),
            ])
            ->emptyStateHeading(__('capell-layout-builder::generic.no_layout_presets'))
            ->emptyStateDescription(__('capell-layout-builder::generic.no_layout_presets_description'))
            ->emptyStateIcon(Heroicon::OutlinedRectangleStack)
            ->defaultSort('updated_at', 'desc');
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return SiteScope::applyForCurrentActor(parent::getEloquentQuery(), denyWhenMissingActor: true)->with('site');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('capell-layout-builder::navigation.layout_presets');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Design;
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-layout-builder::model_labels.layout_presets');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return __('capell-layout-builder::model_labels.layout_preset');
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListLayoutPresets::route('/'),
        ];
    }
}
