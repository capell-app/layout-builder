<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Actions\EditorDrafts\SaveEditorDraftAction;
use Capell\LayoutBuilder\Exceptions\PageItemsNotSavedException;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * In the full-screen editor every save goes in the page's draft, and Publish puts it live. The editor itself does not know:
 * each request works on the page as the draft has it, see {@see EditorDraftWorld}. The builder in the page form and on the
 * layout screen saves as it did.
 */
trait SavesInThePageDraft
{
    #[Locked]
    public bool $savesInPageDraft = false;

    /** The draft this editor shows, or null when the page has none. */
    #[Locked]
    public ?string $pageDraftRevision = null;

    /** The editor's part of that draft. Somebody who saves the page form does not get in the way. */
    #[Locked]
    public ?string $pageDraftPrint = null;

    /** What else was in the draft when the editor was opened, such as words typed in the page form. */
    #[Locked]
    public ?string $restOfDraftPrint = null;

    private ?string $whyDraftIsNotTheOpenedOne = null;

    /**
     * What this answers with a message goes on, and so does the draft. Anything else ends the request.
     *
     * @param  callable(): void  $stopPropagation
     */
    public function exception(Throwable $e, callable $stopPropagation): void
    {
        if (! $e instanceof ValidationException && ! $e instanceof PageItemsNotSavedException) {
            resolve(EditorDraftWorld::class)->abandon();
        }
    }

    /** What a save is answered with: where the change is kept in a draft, that it is not live yet. */
    public function savedText(string $key): string
    {
        return $this->savesInPageDraft ? $this->savedInDraftSentence() : (string) __($key);
    }

    protected function openPageDraft(): void
    {
        $actor = Filament::auth()->user();

        $this->savesInPageDraft = $this->fullScreen
            && $actor !== null
            && $this->page instanceof Page
            && ! $this->page->trashed()
            && ! PageReviewGuard::isStagedCopy($this->page)
            // Where a copy of the page can hold them, changes wait there. Everybody else who may edit the page shares its draft.
            && ! (PageReviewGuard::canStage($this->page) && PageReviewGuard::requiresReview($actor, $this->page))
            && Gate::forUser($actor)->allows('update', $this->page);

        $this->showPageDraft(isOpening: true);
    }

    protected function showPageDraft(bool $isOpening = false): void
    {
        if (! $this->savesInPageDraft || ! $this->page instanceof Page) {
            return;
        }

        $draft = PageDraft::of($this->page);
        $part = $draft?->part(EditorDraftPart::KEY);

        if ($isOpening) {
            $this->restOfDraftPrint = $this->printOfRest($draft);
        }

        if ($isOpening || $this->printOf($part) === $this->pageDraftPrint) {
            $this->pageDraftRevision = $draft?->revision;
            $this->pageDraftPrint = $this->printOf($part);
        } else {
            $this->whyDraftIsNotTheOpenedOne = $this->draftMovedOn($draft);
        }

        resolve(EditorDraftWorld::class)->enter($this->page, $this->integerKey($this->layout), $part, $this->widgetKeysOnScreen());
        $this->page->refresh();
        $this->layout->refresh();
    }

    /** Asked before a save, so that nothing says "saved" when somebody else's draft is in the way. */
    protected function refuseSaveOverAnotherDraft(): void
    {
        if ($this->whyDraftIsNotTheOpenedOne !== null) {
            $this->tellDraftWasNotSaved($this->whyDraftIsNotTheOpenedOne);

            throw ValidationException::withMessages(['pageDraft' => $this->whyDraftIsNotTheOpenedOne]);
        }
    }

    /**
     * Whether somebody changed the rest of the draft since the editor was opened. Saving in the draft leaves that as it is,
     * so it goes on. Whoever puts the draft live, dates it or throws it away does that to words they never saw.
     */
    protected function draftHasUnseenWords(): bool
    {
        return $this->page instanceof Page && $this->printOfRest(PageDraft::of($this->page)) !== $this->restOfDraftPrint;
    }

    /** @throws PageDraftSavedMeanwhileException */
    protected function refuseUnseenWords(): void
    {
        throw_if($this->draftHasUnseenWords(), PageDraftSavedMeanwhileException::class, $this->page instanceof Page ? PageDraft::of($this->page) : null);
    }

    /** Before the editor is drawn, so that the page around it hears of the save. */
    protected function keepPageDraft(): void
    {
        resolve(EditorDraftWorld::class)->keep(fn (?array $part) => $this->storePageDraft($part), $this->widgetKeysOnScreen());
    }

    protected function leavePageDraft(): void
    {
        ['changed' => $changed, 'part' => $part] = resolve(EditorDraftWorld::class)->leave($this->widgetKeysOnScreen());

        if ($changed) {
            $this->storePageDraft($part);
        }
    }

    /** @param  array{layout: int, rows: array<string, array<int, array{was: array<string, bool|float|int|string|null>|null, now: array<string, bool|float|int|string|null>|null}>>, headline: array<int, array<string, array{was: mixed, now: mixed}>>}|null  $part */
    private function storePageDraft(?array $part): void
    {
        $actor = Filament::auth()->user();

        if (! $this->page instanceof Page || $actor === null) {
            return;
        }

        if ($this->whyDraftIsNotTheOpenedOne !== null) {
            $this->tellDraftWasNotSaved($this->whyDraftIsNotTheOpenedOne);

            return;
        }

        try {
            $draft = SaveEditorDraftAction::run($this->page, $actor, $part, $this->pageDraftRevision);
        } catch (PageDraftSavedMeanwhileException $exception) {
            $this->tellDraftWasNotSaved($this->draftMovedOn($exception->draft));

            return;
        } catch (AuthorizationException $exception) {
            $this->tellDraftWasNotSaved($exception->getMessage());

            return;
        }

        $this->pageDraftRevision = $draft?->revision;
        $this->pageDraftPrint = $this->printOf($draft?->part(EditorDraftPart::KEY));
        $this->dispatch('capell-layout-builder-page-draft-saved', revision: $this->pageDraftRevision);
    }

    private function draftMovedOn(?PageDraft $draft): string
    {
        $name = $draft?->savedBy?->getAttribute('name');

        return $draft instanceof PageDraft
            ? (string) __('capell-admin::page_drafts.saved_meanwhile', ['name' => is_string($name) ? $name : __('capell-admin::page_drafts.deleted_account')])
            : (string) __('capell-admin::page_drafts.gone_meanwhile');
    }

    private function tellDraftWasNotSaved(string $reason): void
    {
        Notification::make('page-draft-not-saved')
            ->title($reason)
            ->body(__('capell-layout-builder::message.draft_not_saved'))
            ->danger()
            ->persistent()
            ->send();
    }

    /** @return list<string> */
    private function widgetKeysOnScreen(): array
    {
        $keys = [];

        foreach ($this->containers ?? [] as $container) {
            foreach (LayoutWidgetData::fromContainer($container) as $widget) {
                $keys[] = (string) LayoutWidgetData::key($widget);
            }
        }

        return $keys;
    }

    private function printOfRest(?PageDraft $draft): ?string
    {
        $rest = Arr::except($draft->parts ?? [], EditorDraftPart::KEY);

        return $rest === [] ? null : $this->printOf($rest);
    }

    /** @param  array<array-key, mixed>|null  $part */
    private function printOf(?array $part): ?string
    {
        return $part === null ? null : hash('xxh128', json_encode($part, JSON_THROW_ON_ERROR));
    }
}
