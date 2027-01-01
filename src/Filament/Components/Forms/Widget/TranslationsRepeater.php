<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\Admin\Actions\MutateContentPresenterAction;
use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\Admin\Filament\Components\Forms\TranslationLanguageSelect;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\EmptyWidgetRules;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class TranslationsRepeater
{
    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $components
     */
    public static function make(Schema $configurator, array $components = []): RepeaterTabs
    {
        return WidgetWordsRepeater::make('translations')
            ->when(
                $configurator->getOperation() === 'replicate',
                fn (WidgetWordsRepeater $repeater): WidgetWordsRepeater => $repeater->withoutRelationship(),
            )
            ->mutateRelationshipDataBeforeFillUsing(function (array $data) use ($configurator): array {
                $data['content'] = self::normalizeContentForFill(
                    $data['content'] ?? [],
                    self::getContentStructure($configurator),
                );

                $record = $configurator->getRecord();

                // Typing into the box would otherwise go on behind a name nobody typed.
                if ($record instanceof Widget && resolve(EmptyWidgetRules::class)->isInstalledName($record->getMetaComponent(), $data['title'] ?? null)) {
                    $data['title'] = null;
                }

                return $data;
            })
            ->schema([
                Grid::make(3)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('title')
                            ->label(__('capell-admin::form.title'))
                            ->columnSpan(fn (Get $get): int => $get('language_id') !== null ? 3 : 2)
                            ->requiredBasedOnType()
                            ->helperText(static fn (): ?string => self::slidesStandInstead($configurator->getRecord())
                                ? (string) __('capell-layout-builder::message.empty_widget_hero_slides')
                                : null),
                        TranslationLanguageSelect::make()
                            ->dehydratedWhenHidden()
                            ->hidden(fn (?int $state): bool => (bool) $state),
                    ]),

                ContentEditor::make(structure: self::getContentStructure($configurator))
                    ->requiredBasedOnType(),

                ...$components,
            ]);
    }

    /** A hero with slides shows the slides, so its own words wait until there are none. */
    private static function slidesStandInstead(mixed $record): bool
    {
        return $record instanceof Widget
            && $record->getMetaComponent() === WidgetComponentEnum::Hero->value
            && $record->assets()->exists();
    }

    /**
     * @return null|string|array<int|string, mixed>
     */
    private static function normalizeContentForFill(mixed $content, ?ContentStructure $contentStructure): null|string|array
    {
        if ($contentStructure === ContentStructure::Blocks && is_string($content)) {
            $decodedContent = json_decode($content, true);

            if (is_array($decodedContent)) {
                return $decodedContent;
            }
        }

        return MutateContentPresenterAction::run($content, $contentStructure);
    }

    private static function getContentStructure(Schema $configurator): ?ContentStructure
    {
        $record = $configurator->getRecord();

        if (! $record instanceof Model) {
            return null;
        }

        $type = null;

        if ($record->relationLoaded('blueprint')) {
            $loadedType = $record->getRelationValue('blueprint');
            $type = $loadedType instanceof Blueprint ? $loadedType : null;
        }

        if (! $type instanceof Blueprint && $record->getAttribute('blueprint_id') !== null) {
            $type = Blueprint::query()->find($record->getAttribute('blueprint_id'));
        }

        return $type instanceof Blueprint ? $type->content_structure : null;
    }
}
