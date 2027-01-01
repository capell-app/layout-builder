<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorFields;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\PageWordsWidgetAssetForm;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\WidgetItemAccess;
use Capell\LayoutBuilder\Support\WidgetItemFormOpening;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * The words of the selected widget's items, edited in the visual editor's right-hand panel. Items are sections and
 * other translatable records the widget lists; a linked page keeps its words on its own page.
 */
trait EditsPageWordsInInspector
{
    /** The panel holds an item's words only, so other changes to the item do not stop a save. */
    private const array NOT_IN_WORDS_PANEL = ['item', 'assets', 'pictures'];

    /** @var array<array-key, mixed>|null */
    public ?array $inspectorWordsData = null;

    #[Locked]
    public ?int $inspectorAssetIndex = null;

    #[Locked]
    public ?int $inspectorAssetKey = null;

    /** @var array<int, string> The items to choose between, when the widget has more than one. */
    #[Locked]
    public array $inspectorAssetLabels = [];

    /** @var array{drafts: bool, version: string}|null What the panel was opened on. */
    #[Locked]
    public ?array $inspectorWordsOpening = null;

    /** Goes up each time the panel is filled with stored words, so the browser knows what counts as typed since. */
    #[Locked]
    public int $inspectorWordsRevision = 0;

    public function showsInspectorWords(): bool
    {
        try {
            $this->assertCanEditContent();
            $this->assertChangesDoNotNeedReview();
        } catch (AuthorizationException|AuthenticationException) {
            return false;
        }

        return true;
    }

    public function showInspectorAsset(int $index): void
    {
        $this->assertCanEditContent();

        $record = $this->inspectorWordAsset($index);

        if ($record instanceof WidgetAsset) {
            $this->fillInspectorWords($index, $record);
        }
    }

    /**
     * Opens the item that holds the words clicked on the canvas, if it is not the one already open. With words typed
     * and not saved it opens nothing and returns true, so the browser can ask first.
     */
    public function showInspectorWords(string $words, bool $askFirst = false): bool
    {
        $this->assertCanEditContent();

        $records = $this->inspectorWordAssets();
        $index = $this->inspectorAssetHolding($records, $words);

        if ($index === null || $index === $this->inspectorAssetIndex) {
            return false;
        }

        if ($askFirst) {
            return true;
        }

        $this->fillInspectorWords($index, $records[$index]);

        return false;
    }

    /** Where else the words show and when visitors see a change, or null when there is nothing to warn about. */
    public function inspectorWordsNote(): ?string
    {
        $record = $this->inspectorWordsRecord();

        if (! $record instanceof WidgetAsset) {
            return null;
        }

        $drafts = $this->savesInPageDraft || WidgetItemDraftBridge::keepsDraftsOf($record->asset);
        $elsewhere = WidgetItemAccess::showsOnOtherPages($record, $this->page instanceof Model ? $this->page : null);
        $savesLive = $this->savesInPageDraft && $this->pageSaving?->main === SaveButtonEnum::Save;

        $note = match (true) {
            $savesLive && $elsewhere => (string) __('capell-layout-builder::message.inspector_words_elsewhere_live'),
            $drafts && $elsewhere => (string) __('capell-layout-builder::message.inspector_words_elsewhere_draft'),
            $elsewhere => (string) __('capell-layout-builder::message.inspector_words_elsewhere_live'),
            $drafts || ($this->page instanceof Page && $this->page->publishVisibilityState() !== PublishVisibilityStateEnum::published) => null,
            default => (string) __('capell-layout-builder::message.inspector_words_live'),
        };

        $item = $record->asset;

        return $item instanceof Model && WidgetItemDraftBridge::hasDraftOutOfReach($item, Filament::auth()->user())
            ? trim($note . ' ' . __('capell-layout-builder::message.item_draft_out_of_reach'))
            : $note;
    }

    /** Whether saving the words makes a draft rather than changing the public page. */
    public function inspectorWordsGoToDraft(): bool
    {
        $type = $this->inspectorWordsRecord()?->asset_type;

        return $type !== null && $this->layoutBuilderActionFactory()->isDraftableAssetType(['type' => $type]);
    }

    public function inspectorWordsForm(Schema $schema): Schema
    {
        $schema->statePath('inspectorWordsData');

        $record = $this->inspectorWordsRecord();

        if (! $record instanceof WidgetAsset) {
            return $schema->components([]);
        }

        return InspectorFields::fit(PageWordsWidgetAssetForm::configure(
            $schema->operation('editOption')->record($this->layoutBuilderActionFactory()->itemFormRecord($record)),
        ));
    }

    /** False, with the reason shown, when nothing was saved. */
    public function saveInspectorWords(): bool
    {
        $this->assertCanEditContent();
        $this->assertChangesDoNotNeedReview();

        $record = $this->inspectorWordsRecord();

        if (! $record instanceof WidgetAsset) {
            $this->closeInspectorWidget();

            Notification::make()
                ->title(__('capell-layout-builder::message.inspector_widget_moved'))
                ->warning()
                ->send();

            return false;
        }

        $arguments = $this->inspectorWordsArguments((int) $this->inspectorAssetIndex, $record->asset_type);
        $drafts = WidgetItemDraftBridge::keepsDraftsOf($record->asset);

        if (! DB::transaction(fn (): bool => $this->saveInspectorWordsOf($record, $arguments))) {
            return false;
        }

        $this->markCanvasStale();

        $fresh = $this->inspectorWordsRecord();

        if ($fresh instanceof WidgetAsset) {
            $this->fillInspectorWords((int) $this->inspectorAssetIndex, $fresh);
        }

        // A draft has said where it was saved.
        if (! $drafts) {
            $this->tellPartWasSaved(Notification::make()
                ->title($this->savedText('capell-layout-builder::message.asset_updated'))
                ->success());
        }

        return true;
    }

    /** True, with the reason shown, while somebody else is editing the page. */
    public function refusesWhilePageIsHeld(): bool
    {
        if (! $this->pageIsHeldBySomeoneElse) {
            return false;
        }

        $this->refuseInspectorWords((string) __('capell-layout-builder::message.inspector_words_page_locked'));

        return true;
    }

    /**
     * Reading the form writes the item's words, so every check comes before it is read.
     *
     * @param  array{containerKey: string, widgetIndex: int, index: int, type: string}  $arguments
     */
    private function saveInspectorWordsOf(WidgetAsset $record, array $arguments): bool
    {
        $factory = $this->layoutBuilderActionFactory();
        $form = $this->inspectorWordsForm;

        $factory->assertCanChangeWidgetAssetContent($record, $arguments, wordsOnly: true);

        if ($this->pageIsHeldBySomeoneElse) {
            $this->refuseInspectorWords((string) __('capell-layout-builder::message.inspector_words_page_locked'));

            return false;
        }

        if (! $factory->itemFormIsCurrent($record, $arguments, $this->inspectorWordsOpening, self::NOT_IN_WORDS_PANEL)) {
            return false;
        }

        $this->takePageLock();

        $data = $form->getState(afterValidate: fn (array $data) => $factory->saveItemFormAsDraft($record, $data, $form, PageWordsWidgetAssetForm::configure(...)));

        return $factory->saveWidgetAssetForm($record, $data, $arguments, $form);
    }

    private function refuseInspectorWords(string $reason): void
    {
        Notification::make('inspector-words-not-saved')
            ->title($reason)
            ->warning()
            ->persistent()
            ->send();
    }

    private function openInspectorWords(string $clickedWords): void
    {
        $this->closeInspectorWords();

        if (! $this->showsInspectorWords()) {
            return;
        }

        $records = $this->inspectorWordAssets();

        if ($records === []) {
            return;
        }

        if (count($records) > 1) {
            $this->inspectorAssetLabels = array_map(
                static function (WidgetAsset $record): string {
                    $asset = $record->asset;
                    $label = data_get($asset, 'translation.title', data_get($asset, 'name'));

                    return is_string($label) ? $label : '';
                },
                $records,
            );
        }

        $index = $this->inspectorAssetHolding($records, $clickedWords) ?? array_key_first($records);

        $this->fillInspectorWords($index, $records[$index]);
    }

    private function closeInspectorWords(): void
    {
        $this->inspectorWordsData = null;
        $this->inspectorAssetIndex = null;
        $this->inspectorAssetKey = null;
        $this->inspectorAssetLabels = [];
        $this->inspectorWordsOpening = null;
        $this->inspectorWordsRevision++;
    }

    private function fillInspectorWords(int $index, WidgetAsset $record): void
    {
        $this->inspectorAssetIndex = $index;
        $this->inspectorAssetKey = $this->inspectorRecordKey($record);
        $this->resetValidation();
        // Filament may have built this form earlier in the request, for another item or none.
        $this->cacheSchema('inspectorWordsForm');
        $item = $this->layoutBuilderActionFactory()->itemFormRecord($record)->asset;
        $this->inspectorWordsOpening = $item instanceof Model ? WidgetItemFormOpening::of($item, self::NOT_IN_WORDS_PANEL) : null;
        $this->inspectorWordsForm->fill($this->layoutBuilderActionFactory()->itemFormState($record));
        $this->rememberFilledInspectorForm('inspectorWordsForm');
        $this->inspectorWordsRevision++;
    }

    /** The open item, while it still sits in the same place of the same widget. */
    private function inspectorWordsRecord(): ?WidgetAsset
    {
        if ($this->inspectorAssetIndex === null) {
            return null;
        }

        $record = $this->inspectorWordAsset($this->inspectorAssetIndex);

        return $record instanceof WidgetAsset && $this->inspectorRecordKey($record) === $this->inspectorAssetKey ? $record : null;
    }

    private function inspectorRecordKey(WidgetAsset $record): ?int
    {
        $key = $record->getKey();

        return is_numeric($key) ? (int) $key : null;
    }

    /** @return array<int, WidgetAsset> */
    private function inspectorWordAssets(): array
    {
        $states = data_get($this->assets, [$this->inspectorContainerKey, $this->inspectorWidgetIndex]);
        $records = [];

        foreach (array_keys(is_array($states) ? $states : []) as $index) {
            $record = is_int($index) ? $this->inspectorWordAsset($index) : null;

            if ($record instanceof WidgetAsset) {
                $records[$index] = $record;
            }
        }

        return $records;
    }

    /**
     * The item at one place of the open widget, when the person may change its words. The list of items has travelled
     * through the browser, so what it names is checked against the stored row and the item itself.
     */
    private function inspectorWordAsset(int $index): ?WidgetAsset
    {
        if (! $this->inspectorWidget() instanceof Model) {
            return null;
        }

        $state = data_get($this->assets, [$this->inspectorContainerKey, $this->inspectorWidgetIndex, $index]);
        $type = data_get($state, 'asset_type');

        if (! is_string($type)) {
            return null;
        }

        $arguments = $this->inspectorWordsArguments($index, $type);

        $record = $this->layoutBuilderActionFactory()->findEditableWidgetAsset($arguments);

        if (! $record instanceof WidgetAsset) {
            return null;
        }

        try {
            $this->layoutBuilderActionFactory()->assertCanChangeWidgetAssetContent($record, $arguments, wordsOnly: true);
        } catch (AuthorizationException) {
            return null;
        }

        $item = $record->loadMissing('asset')->asset;

        // A linked page keeps its words on its own page, whatever name the row gives its type.
        return $item instanceof Model && ! $item instanceof Pageable && method_exists($item, 'translations') ? $record : null;
    }

    /** @return array{containerKey: string, widgetIndex: int, index: int, type: string} */
    private function inspectorWordsArguments(int $index, string $type): array
    {
        return [
            'containerKey' => (string) $this->inspectorContainerKey,
            'widgetIndex' => (int) $this->inspectorWidgetIndex,
            'index' => $index,
            'type' => $type,
        ];
    }

    /** @param array<int, WidgetAsset> $records */
    private function inspectorAssetHolding(array $records, string $words): ?int
    {
        $plain = static fn (mixed $value): string => is_string($value)
            ? mb_strtolower(str(html_entity_decode(strip_tags(str_replace('<', ' <', $value))))->squish()->toString())
            : '';
        $needle = $plain(mb_substr($words, 0, 200));

        if (mb_strlen($needle) < 2) {
            return null;
        }

        foreach ($records as $index => $record) {
            $asset = $record->asset;

            if (! $asset instanceof Model) {
                continue;
            }

            $translations = $asset->load('translations')->getRelation('translations');

            foreach ($translations instanceof Collection ? $translations : [] as $translation) {
                $text = implode(' ', array_map($plain, [
                    $translation->getAttribute('title'),
                    data_get($translation->getAttribute('meta'), 'summary'),
                    $translation->getAttribute('content'),
                ]));

                // Markup inside a word or before punctuation leaves a space the page does not show.
                if (str_contains(str_replace(' ', '', $text), str_replace(' ', '', $needle))) {
                    return $index;
                }
            }
        }

        return null;
    }
}
