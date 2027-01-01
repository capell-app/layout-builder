<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Exceptions\PageHeadlineNotSavedException;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\Canvas\PanelFormState;
use Capell\LayoutBuilder\Support\Canvas\UnsavedPanelValues;
use Capell\LayoutBuilder\Support\PageHeadline;
use Capell\LayoutBuilder\Support\WidgetItemAccess;
use Closure;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Renderless;

/**
 * Shows on the canvas what is typed in the panel before it is saved. The values go through the steps of a save on
 * copies, and are kept with the canvas draft for this person. Nothing is stored and no public copy is cleared.
 *
 * @phpstan-import-type Words from UnsavedPanelValues
 * @phpstan-import-type PanelValues from UnsavedPanelValues
 */
trait DrawsUnsavedInspectorValues
{
    /**
     * Takes what is typed for the next drawing of the canvas. The browser says which of the two forms were typed in.
     * The answer names the page parts to draw again. It is null when there is no canvas. The panel itself is not drawn.
     *
     * @return array{url: string, widgets: list<string>}|null
     */
    #[Renderless]
    public function drawInspector(bool $words, bool $settings): ?array
    {
        $this->ensureLoaded();
        $url = $this->canvasFrameUrl();

        if ($url === null) {
            return null;
        }

        $drafts = resolve(LayoutCanvasDraftStore::class);
        $kept = $drafts->typed($this->canvasDraftToken);
        $widget = $this->inspectorWidget();
        $record = $words ? $this->inspectorWordsRecord() : null;
        $values = $settings && $widget instanceof Widget && $this->inspectorWidgetData !== null ? $this->typedWidgetValues($widget, $kept) : [];
        $item = $record instanceof WidgetAsset ? $this->typedItemValues($record, $kept) : [];

        if (isset($item['item'])) {
            $values['item'] = $item['item'];
        }

        $drafts->putTyped($this->canvasDraftToken, $values, $kept['good']);

        return ['url' => $url, 'widgets' => $this->canvasPartsShowing($widget, $record)];
    }

    /** The page part a widget is drawn in, as the public layout names it. */
    public function canvasWidgetDomId(string $containerKey, int|string $widgetIndex): string
    {
        $layoutKey = $this->layout->getKey();

        return 'layout-widget-' . hash('xxh128', (is_scalar($layoutKey) ? (string) $layoutKey : '') . ':' . $containerKey . ':' . $widgetIndex);
    }

    /** Keeps the state a form was filled with, so a value refused before anything was drawn has one to fall back on. */
    private function rememberFilledInspectorForm(string $form): void
    {
        if ($this->canvasDraftToken === '') {
            return;
        }

        $drafts = resolve(LayoutCanvasDraftStore::class);
        $kept = $drafts->typed($this->canvasDraftToken);
        $filled = $form === 'inspectorWidgetForm' ? $this->inspectorWidgetData : $this->inspectorWordsData;
        $kept['good'][$form] = PanelFormState::pack($filled ?? []);
        $values = $kept['values'];

        if ($form === 'inspectorWidgetForm') {
            unset($values['widget'], $values['page']);
        } else {
            unset($values['item']);
        }

        $drafts->putTyped($this->canvasDraftToken, $values, $kept['good']);
    }

    private function forgetDrawnInspectorValues(): void
    {
        resolve(LayoutCanvasDraftStore::class)->forgetTyped($this->canvasDraftToken);
    }

    /**
     * @param  array{values: PanelValues, good: array<string, array<array-key, mixed>>}  $kept
     * @return array{widget?: array{id: int, attributes: array<string, mixed>, words: Words}, page?: array{words: Words}}
     */
    private function typedWidgetValues(Widget $widget, array &$kept): array
    {
        $this->assertCanChangeWidget($widget);

        $last = $kept['values'];
        unset($last['item']);

        /** @var array{widget: array{id: int, attributes: array<string, mixed>, words: Words}, page?: array{words: Words}}|null $values */
        $values = $this->readAsTyped('inspectorWidgetForm', 'inspectorWidgetData', $kept, function (Schema $form) use ($widget): array {
            $record = $form->getRecord();
            $record = $record instanceof Widget ? $record : $widget;

            $words = $this->typedWords($form);
            // Reads the form as a save does, without the step that saves its relationships.
            $data = $form->getState(shouldCallHooksBefore: false);
            $page = $this->typedPageWords($record, $data);

            return [
                'widget' => [
                    'id' => $widget->id,
                    'attributes' => $this->layoutBuilderActionFactory()->widgetAsTyped($form, $record, $data)->getDirty(),
                    'words' => $words,
                ],
                ...$page === [] ? [] : ['page' => ['words' => $page]],
            ];
        });

        return $values ?? $last;
    }

    /**
     * @param  array{values: PanelValues, good: array<string, array<array-key, mixed>>}  $kept
     * @return array{item?: array{types: list<string>, id: string, words: Words}}
     */
    private function typedItemValues(WidgetAsset $record, array &$kept): array
    {
        $this->layoutBuilderActionFactory()->assertCanChangeWidgetAssetContent($record, $this->inspectorWordsArguments((int) $this->inspectorAssetIndex, $record->asset_type), wordsOnly: true);

        $last = $kept['values'];
        unset($last['widget'], $last['page']);
        $item = $record->asset;
        $key = $item?->getKey();

        if (! $item instanceof Model || ! is_scalar($key)) {
            return $last;
        }

        /** @var array{item: array{types: list<string>, id: string, words: Words}}|null $values */
        $values = $this->readAsTyped('inspectorWordsForm', 'inspectorWordsData', $kept, fn (Schema $form): array => [
            'item' => ['types' => WidgetItemAccess::typeNames($item), 'id' => (string) $key, 'words' => $this->typedWords($form)],
        ]);

        return $values ?? $last;
    }

    /**
     * Reads a panel form as a save would, with the last good value in the place of each one that cannot be saved. The
     * form and its messages are left as they were: a value is refused in the panel only when somebody saves.
     *
     * @param  'inspectorWidgetData'|'inspectorWordsData'  $property
     * @param  array{values: PanelValues, good: array<string, array<array-key, mixed>>}  $kept
     * @param  Closure(Schema): array<string, mixed>  $read
     * @return array<string, mixed>|null null when it cannot be drawn
     */
    private function readAsTyped(string $name, string $property, array &$kept, Closure $read): ?array
    {
        $typed = $this->{$property} ?? [];
        $messages = $this->getErrorBag();
        $form = $this->getSchema($name);

        try {
            $refused = $form instanceof Schema ? $this->refusedInspectorPaths($form, $property) : [];

            if ($refused !== []) {
                $this->{$property} = PanelFormState::withLastGood($typed, $kept['good'][$name] ?? [], $refused);
                $form = $this->cacheSchema($name);

                // Two values can be refused only together, and then neither is the one to blame.
                if (! $form instanceof Schema || $this->refusedInspectorPaths($form, $property) !== []) {
                    return null;
                }
            }

            if (! $form instanceof Schema) {
                return null;
            }

            $values = $read($form);
            $kept['good'][$name] = PanelFormState::pack($this->{$property} ?? []);

            return $values;
        } finally {
            $this->{$property} = $typed;
            $this->cacheSchema($name);
            $this->setErrorBag($messages);
        }
    }

    /** @return list<string> dot paths within the form */
    private function refusedInspectorPaths(Schema $form, string $property): array
    {
        $state = [$property => $this->{$property}];
        $form->mutateStateForValidation($state);

        return array_values(array_map(
            static fn (string $path): string => substr($path, strlen($property) + 1),
            Validator::make($state, $form->getValidationRules())->errors()->keys(),
        ));
    }

    /**
     * The words of each language as a save would write them, by language: a draft of an item holds other records than
     * the ones the page shows.
     *
     * @return Words
     */
    private function typedWords(Schema $form): array
    {
        $words = [];

        foreach ($form->getFlatComponents(withActions: false) as $repeater) {
            if (! $repeater instanceof TranslationsRepeater || $repeater->isDisabled()) {
                continue;
            }

            $stored = $repeater->getCachedExistingRecords();

            foreach ($repeater->getItems() as $key => $row) {
                $translation = $stored->get($key);

                if (! $translation instanceof Translation) {
                    continue;
                }

                $data = $repeater->mutateRelationshipDataBeforeSave($row->getState(shouldCallHooksBefore: false), record: $translation);

                if ($data === null) {
                    continue;
                }

                $copy = clone $translation;
                $copy->fill(PanelFormState::withoutChosenFiles($data, $translation->attributesToArray()));
                $words[(int) $translation->language_id] = Arr::only($copy->getAttributes(), ['title', 'content', 'meta']);
            }
        }

        return $words;
    }

    /**
     * The Hero's heading is the page's own, so it is drawn on the page.
     *
     * @param  array<array-key, mixed>  $data
     * @return Words
     */
    private function typedPageWords(Widget $widget, array $data): array
    {
        $headlines = new PageHeadline($this);

        try {
            $headline = $headlines->requested($widget, $data);
            $formatted = $headlines->requestedFormatted($widget, $data);
        } catch (AuthorizationException|PageHeadlineNotSavedException) {
            return [];
        }

        $words = $headline === null && $formatted === null ? null : $headlines->withHeadline($headline, formatted: $formatted);

        return $words instanceof Translation ? [(int) $words->language_id => Arr::only($words->getAttributes(), ['meta'])] : [];
    }

    /**
     * Every place on the page that shows the widget or the item.
     *
     * @return list<string>
     */
    private function canvasPartsShowing(?Widget $widget, ?WidgetAsset $record): array
    {
        $parts = [];

        foreach ($this->containers ?? [] as $containerKey => $container) {
            foreach (is_array($container['widgets'] ?? null) ? $container['widgets'] : [] as $index => $placed) {
                $items = data_get($this->assets, [$containerKey, $index]);
                $showsItem = $record instanceof WidgetAsset && collect(is_array($items) ? $items : [])->contains(
                    static fn (mixed $item): bool => data_get($item, 'asset_type') === $record->asset_type && (string) data_get($item, 'asset_id') === (string) $record->asset_id,
                );

                if ($showsItem || ($widget instanceof Widget && data_get($placed, 'widget_key') === $widget->key)) {
                    $parts[] = $this->canvasWidgetDomId($containerKey, $index);
                }
            }
        }

        return $parts;
    }
}
