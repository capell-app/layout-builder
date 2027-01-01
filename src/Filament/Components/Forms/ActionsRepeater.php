<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms;

use Capell\Admin\Filament\Components\Forms\IconPicker;
use Capell\Admin\Filament\Components\Forms\PageSelect;
use Capell\Admin\Filament\Components\Forms\SiteSelect;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\LayoutBuilder\Enums\ActionColorEnum;
use Capell\LayoutBuilder\Enums\ActionLinkEnum;
use Capell\LayoutBuilder\Enums\ActionTargetEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WordsInOtherLanguages;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class ActionsRepeater extends Repeater
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::generic.action'))
            ->statePath('actions')
            ->columnSpanFull()
            ->collapsed(function (?Schema $item): bool {
                $rawState = $item?->getRawState();
                $state = $rawState instanceof Arrayable ? $rawState->toArray() : (is_array($rawState) ? $rawState : []);

                return (isset($state['pageable_id']) && filled($state['pageable_id'])) || (isset($state['url']) && filled($state['url']));
            })
            ->cloneable()
            ->orderColumn()
            ->defaultItems(0)
            ->addActionLabel(__('capell-layout-builder::button.add_action'))
            ->itemLabel(function (array $state, string $key): string {
                $type = $this->getItemType($key);

                if (! $type instanceof ActionLinkEnum) {
                    return __('capell-layout-builder::generic.inspector_buttons');
                }

                $label = $state['label'] ?? null;

                if (filled($label)) {
                    return $label;
                }

                $itemLabel = match ($type) {
                    ActionLinkEnum::Page => (function () use ($state): ?string {
                        $pageableType = $state['pageable_type'] ?? null;
                        $pageableId = $state['pageable_id'] ?? null;

                        if (! is_string($pageableType) || blank($pageableType) || blank($pageableId)) {
                            return null;
                        }

                        $modelClass = Relation::getMorphedModel($pageableType) ?? $pageableType;

                        if (! is_string($modelClass) || ! is_subclass_of($modelClass, Model::class) || ! is_subclass_of($modelClass, Pageable::class)) {
                            return null;
                        }

                        $name = SiteAccess::current()->scope($modelClass::query())->whereKey($pageableId)->value('name');

                        return is_string($name) ? $name : null;
                    })(),
                    ActionLinkEnum::Link => $state['url'],
                    ActionLinkEnum::VideoPopup => $state['video_url'] ?? null,
                };

                if (filled($itemLabel)) {
                    return __(
                        'capell-layout-builder::generic.action_type_label',
                        ['type' => $type->getLabel(), 'label' => $itemLabel],
                    );
                }

                return __('capell-layout-builder::generic.inspector_buttons');
            })
            ->schema(WordsInOtherLanguages::offer([
                ToggleButtons::make('type')
                    ->label(__('capell-admin::form.type'))
                    ->required()
                    ->grouped()
                    ->live()
                    ->options(ActionLinkEnum::class)
                    ->afterStateUpdated(function (?ActionLinkEnum $state, Set $set): void {
                        if ($state === ActionLinkEnum::Page) {
                            $set('url', null);
                            $set('video_url', null);
                        }

                        if ($state === ActionLinkEnum::Link) {
                            $set('pageable_id', null);
                            $set('video_url', null);
                        }

                        if ($state === ActionLinkEnum::VideoPopup) {
                            $set('pageable_id', null);
                            $set('url', null);
                        }
                    }),
                Grid::make(['md' => 2, 'lg' => 3])
                    ->visible(fn (Get $get): bool => $get('type') === ActionLinkEnum::Page)
                    ->columnSpanFull()
                    ->schema([
                        PageSelect::make('pageable_id')
                            ->required()
                            ->reactive()
                            ->columnSpan(['lg' => 2]),
                        SiteSelect::make('site_id')
                            ->preload()
                            ->reactive(),
                    ]),

                TextInput::make('url')
                    ->label(__('capell-admin::form.url'))
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => $get('type') === ActionLinkEnum::Link)
                    ->validationAttribute(__('capell-admin::form.url'))
                    ->required()
                    ->lazy(),

                TextInput::make('video_url')
                    ->label(__('capell-layout-builder::generic.video_url'))
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => $get('type') === ActionLinkEnum::VideoPopup)
                    ->validationAttribute(__('capell-layout-builder::generic.video_url'))
                    ->required()
                    ->url()
                    ->lazy(),

                Grid::make()
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('label')
                            ->label(__('capell-admin::form.label')),
                        IconPicker::make('icon')
                            ->label(__('capell-admin::form.icon')),
                        Select::make('color')
                            ->label(__('capell-admin::form.color'))
                            ->options(ActionColorEnum::class),
                        Select::make('target')
                            ->label(__('capell-admin::form.url_target'))
                            ->options(ActionTargetEnum::class),
                    ]),
            ]));
    }

    private function getItemType(string $key): ?ActionLinkEnum
    {
        $type = $this->getRawState()[$key]['type'] ?? null;

        if ($type === null) {
            return null;
        }

        if ($type instanceof ActionLinkEnum) {
            return $type;
        }

        return ActionLinkEnum::from($type);
    }
}
