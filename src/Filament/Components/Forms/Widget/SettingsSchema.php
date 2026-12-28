<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\Admin\Filament\Components\Forms\NameInput;
use Capell\Admin\Filament\Components\Forms\StatusToggle;
use Capell\Core\Support\Slug\SlugGenerator;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\Rules\Unique;

class SettingsSchema
{
    /** @var list<string> */
    public const array CREATE_OPERATIONS = ['create', 'createOption', 'replicate'];

    /** Marks the fields that say which widget this is and when it shows, not what it looks like or holds. */
    public const string IDENTITY = 'widget-identity';

    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $components
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    public static function make(Schema $configurator, array $components = []): array
    {
        return [
            // On create the Name and Blueprint fields sit at the top of the form
            // (CreateDetailsSchema), so the sidebar does not repeat them.
            NameInput::make('name')
                ->meta(self::IDENTITY, true)
                ->required()
                ->hiddenOn(self::CREATE_OPERATIONS)
                ->afterStateUpdatedJs(function (string $operation): string {
                    if (! in_array($operation, ['create', 'createOption', 'replicate'], true)) {
                        return '';
                    }

                    return SlugGenerator::slugifyState("\$state ?? ''", 'key');
                }),

            TextInput::make('key')
                ->meta(self::IDENTITY, true)
                ->label(__('capell-admin::form.key'))
                ->placeholder(__('capell-admin::generic.key_placeholder'))
                ->alphaDash()
                ->required()
                ->maxLength(128)
                ->unique(
                    table: Widget::class,
                    ignoreRecord: $configurator->getOperation() !== 'replicate',
                    modifyRuleUsing: fn (Unique $rule) => $rule->withoutTrashed(),
                ),

            TypeSelect::make('blueprint_id')
                ->meta(self::IDENTITY, true)
                ->hiddenOn(self::CREATE_OPERATIONS)
                ->withRelation()
                ->when(
                    $configurator->isCreating(),
                    fn (TypeSelect $component): TypeSelect => $component->withCreateForm(),
                    fn (TypeSelect $component): TypeSelect => $component->withEditForm(),
                ),

            ...$components,

            // On edit, status + publish dates are owned by the PublishStatusPanel
            // pinned to the top of the sidebar; keep the inline fields only for
            // create/option flows where there is no record to act on yet.
            Grid::make()
                ->columns(['default' => 1, 'md' => 2, '2xl' => 1])
                ->hiddenOn('edit')
                ->meta(self::IDENTITY, true)
                ->schema([
                    Grid::make()
                        ->columnSpan(1)
                        ->columns(1)
                        ->schema([
                            StatusToggle::make('status'),
                            DateTimePicker::make('visible_from')
                                ->label(__('capell-layout-builder::table.visible_from')),
                            DateTimePicker::make('visible_until')
                                ->label(__('capell-layout-builder::table.visible_until')),
                        ]),
                ]),
        ];
    }
}
