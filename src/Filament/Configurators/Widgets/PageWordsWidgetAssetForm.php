<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * The words a widget's item shows on the page, and nothing else, for the visual editor's right-hand panel. It saves
 * through the same path as the item's full form. An item can say which words the page does not show with
 * `meta.content_contract` (`title`, `summary` or `content` set to false).
 */
class PageWordsWidgetAssetForm extends RegisteredAssetWidgetAssetForm
{
    #[Override]
    protected function getAssetSchema(Schema $configurator): array
    {
        $record = $configurator->getRecord();
        $asset = $record instanceof WidgetAsset ? $record->loadMissing('asset')->asset : null;

        if (! $asset instanceof Model) {
            return [];
        }

        $meta = $asset->getAttribute('meta');
        $hidden = static fn (string $field): bool => data_get($meta, 'content_contract.' . $field) === false;
        $hasSummary = static fn (?Model $translation): bool => filled(data_get($translation?->getAttribute('meta'), 'summary'));
        $blueprint = method_exists($asset, 'blueprint') ? $asset->getRelationValue('blueprint') : null;
        $structure = $blueprint instanceof Blueprint ? $blueprint->content_structure : null;

        return [
            TranslationsRepeater::make('translations')
                ->hiddenLabel()
                ->schema([
                    TextInput::make('title')
                        ->label(__('capell-layout-builder::form.words_heading'))
                        ->hidden($hidden('title')),
                    Textarea::make('meta.summary')
                        ->label(__('capell-layout-builder::form.words_text'))
                        ->autosize()
                        ->rows(3)
                        ->visible(fn (?Model $record): bool => ! $hidden('summary') && $hasSummary($record)),
                    ContentEditor::make(structure: $structure)
                        ->label(fn (?Model $record): string => $hasSummary($record)
                            ? __('capell-layout-builder::form.words_more_text')
                            : __('capell-layout-builder::form.words_text'))
                        ->visible(fn (?Model $record): bool => ! $hidden('content')
                            && (! $hasSummary($record) || filled($record?->getAttribute('content')))),
                ])
                ->addable(false)
                ->deletable(false)
                ->cloneable(false),
        ];
    }

    /**
     * Extensions add settings to an item's full form; the words panel stays words only.
     */
    #[Override]
    protected function extendAssetComponents(Schema $configurator, array $components): array
    {
        return $components;
    }
}
