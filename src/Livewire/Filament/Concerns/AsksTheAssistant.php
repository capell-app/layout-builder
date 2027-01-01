<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\LayoutBuilder\Bridges\AiOrchestrator\EditorAssistant;
use Capell\LayoutBuilder\Bridges\AiOrchestrator\MarkedWords;
use Capell\LayoutBuilder\Bridges\AiOrchestrator\PageWordsForAssistant;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * The assistant in the full-screen editor. It answers questions about the open page and can suggest new words for it.
 * They go in the page's draft when the person presses Keep, and nowhere else. The panel is AI Orchestrator's, the same one
 * as on every admin screen. The conversation is kept by the browser, so only a change draws the editor again.
 */
trait AsksTheAssistant
{
    /**
     * What was stored for words that the assistant's took the place of, by their mark and their text. The browser has only
     * the text, and Undo gives back exactly what stood there.
     *
     * @var array<string, array<string, string>>
     */
    #[Locked]
    public array $wordsAssistantReplaced = [];

    public function showsAssistant(): bool
    {
        return $this->fullScreen && $this->page instanceof Model && $this->canEditContent() && EditorAssistant::available();
    }

    /** Only where a save goes in the page's draft, and nobody else holds the page. Elsewhere it answers and changes nothing. */
    public function assistantChangesWords(): bool
    {
        return $this->showsAssistant() && $this->whyWordsCannotChange() === null;
    }

    public function whatTheAssistantSends(): string
    {
        return EditorAssistant::whatIsSent($this->assistantSiteId());
    }

    /** The mark of this sign-in, under which the browser tab keeps the conversation. */
    public function assistantConversation(): string
    {
        return EditorAssistant::conversation();
    }

    /** Set where contact details go out unhidden: what was said about another site then stays out of the question. */
    public function assistantSiteApart(): string
    {
        return EditorAssistant::siteApart($this->assistantSiteId());
    }

    public function assistantSignOutUrl(): string
    {
        return (string) Filament::getLogoutUrl();
    }

    /**
     * @param  array<array-key, mixed>  $earlier  what was said before, as the browser kept it
     * @return array{id?: int, problem?: string}
     */
    #[Renderless]
    public function askAssistant(string $question, array $earlier = []): array
    {
        $person = $this->personAskingTheAssistant();

        if (! $this->showsAssistant()) {
            return ['problem' => EditorAssistant::gone()];
        }

        $turns = [];

        foreach ($earlier as $turn) {
            $asked = is_array($turn) ? ($turn['question'] ?? null) : null;
            $answered = is_array($turn) ? ($turn['answer'] ?? null) : null;

            if (is_string($asked) && is_string($answered)) {
                $turns[] = ['question' => $asked, 'answer' => $answered];
            }
        }

        return EditorAssistant::ask($this, $person, $question, $turns, $this->assistantSiteId());
    }

    /** @return array{waiting?: true, problem?: string, answer?: string, suggestions?: list<array{label: string, text: string}>, changes?: list<array{mark: string, label: string, old: string, text: string}>, leftOut?: bool} */
    #[Renderless]
    public function readAssistantAnswer(int $questionId): array
    {
        return EditorAssistant::read($this, $this->personAskingTheAssistant(), $questionId);
    }

    #[Renderless]
    public function stopAssistant(int $questionId): void
    {
        EditorAssistant::stop($this->personAskingTheAssistant(), $questionId);
    }

    /**
     * Puts new words in the page's draft: Keep with the suggested ones, Undo with the old ones. Where they go is looked
     * up again here with the rights of this moment, and words that somebody changed in between are left alone.
     *
     * @param  array<array-key, mixed>  $changes  `mark`, `old` and `text` of each, as the browser has them
     * @return array{done: array<string, string>, problem?: string} the words as they are now, by their mark
     */
    public function changeWordsInDraft(array $changes): array
    {
        $this->personAskingTheAssistant();
        $problem = $this->whyWordsCannotChange();

        if ($problem !== null) {
            return ['done' => [], 'problem' => $problem];
        }

        $this->ensureLoaded();
        // Undo asks no service for anything, so it goes on when the AI service or its limit is gone.
        $marked = new PageWordsForAssistant($this, marks: true)->marked();
        $wanted = [];

        foreach ($changes as $change) {
            $mark = is_array($change) ? ($change['mark'] ?? null) : null;
            $text = is_array($change) ? ($change['text'] ?? null) : null;
            $words = is_string($mark) ? ($marked[$mark] ?? null) : null;

            if (! $words instanceof MarkedWords || ! is_string($text) || $words->text !== ($change['old'] ?? null)) {
                continue;
            }

            $before = $this->storedBeforeAssistant($mark, $text);

            // What stood here before may come back whatever it is. New words have to fit.
            if ($before !== null || $words->fits($text)) {
                $wanted[$mark] = [$words, $text, $before];
            }
        }

        if ($wanted === []) {
            return ['done' => [], 'problem' => (string) __('capell-layout-builder::assistant.words_changed_since')];
        }

        $this->takePageLock();
        $revision = $this->pageDraftRevision;

        DB::transaction(function () use ($wanted): void {
            foreach ($wanted as [$words, $text, $before]) {
                $words->replaceWith($this, $text, $before);
            }
        });

        foreach ($wanted as [$words]) {
            $this->showChangedWords($words);
        }

        // Asked now and not when the request ends: the answer must not say that it is in the draft when it is not.
        $this->keepPageDraft();

        if ($this->pageDraftRevision === $revision) {
            return ['done' => [], 'problem' => (string) __('capell-layout-builder::message.draft_not_saved')];
        }

        $now = new PageWordsForAssistant($this, marks: true)->marked();
        $done = [];

        foreach ($wanted as $mark => [$words, $text]) {
            $this->wordsAssistantReplaced[$mark][$words->text] = $words->stored;
            $done[$mark] = isset($now[$mark]) ? $now[$mark]->text : $text;
        }

        return count($done) === count($changes)
            ? ['done' => $done]
            : ['done' => $done, 'problem' => (string) __('capell-layout-builder::assistant.words_changed_since')];
    }

    private function whyWordsCannotChange(): ?string
    {
        return match (true) {
            ! $this->savesInPageDraft => (string) __('capell-layout-builder::assistant.words_not_here'),
            $this->whyDraftIsNotTheOpenedOne !== null => $this->whyDraftIsNotTheOpenedOne,
            $this->pageIsHeldBySomeoneElse => (string) __('capell-layout-builder::message.theme_page_locked'),
            default => null,
        };
    }

    /** The canvas, and the panel the words were open in: its Save would put the old ones back. */
    private function showChangedWords(MarkedWords $words): void
    {
        // The list of widgets and items names them by their own copy of the words.
        foreach ([$words->widget, $words->item?->asset] as $named) {
            if ($named instanceof Model && $named->relationLoaded('translation')) {
                $named->load('translation');
            }
        }

        $this->widgetWasSaved($words->widget);

        if ($this->inspectorWidgetId === $words->widget->getKey()) {
            $this->inspectorWidgetRevision++;
        }

        $open = $words->item instanceof WidgetAsset ? $this->inspectorWordsRecord() : null;

        if ($open instanceof WidgetAsset && $this->inspectorAssetIndex !== null && $open->is($words->item)) {
            $this->fillInspectorWords($this->inspectorAssetIndex, $open);
        }
    }

    /** The right to change the page's words is asked each time: it can be taken away while the editor is open. */
    private function personAskingTheAssistant(): Authenticatable&Model
    {
        $this->assertCanEditContent();
        $person = Filament::auth()->user();

        throw_unless($person instanceof Model, AuthenticationException::class);

        return $person;
    }

    private function storedBeforeAssistant(string $mark, string $text): ?string
    {
        return $this->wordsAssistantReplaced[$mark][$text] ?? null;
    }

    private function assistantSiteId(): ?int
    {
        $siteId = $this->getSite()?->getKey();

        return is_numeric($siteId) ? (int) $siteId : null;
    }
}
