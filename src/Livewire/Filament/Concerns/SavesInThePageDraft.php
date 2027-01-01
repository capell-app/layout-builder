<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Actions\EditorDrafts\SaveEditorDraftAction;
use Capell\LayoutBuilder\Exceptions\PageItemsNotSavedException;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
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

    /** The colleague who changed that since. Once this person saves the editor's part, the draft names them as the last one. */
    #[Locked]
    public ?string $restOfDraftBy = null;

    /** The version of the page itself when the editor was opened. */
    #[Locked]
    public int $pageVersionOpen = 0;

    private ?string $whyDraftIsNotTheOpenedOne = null;

    /** The colleague who saved the page itself since. */
    private ?string $pageSavedBy = null;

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
            && (! PageReviewGuard::canStage($this->page) || ! PageReviewGuard::requiresReview($actor, $this->page))
            && Gate::forUser($actor)->allows('update', $this->page);

        if ($this->savesInPageDraft && $this->page instanceof Page) {
            $this->pageVersionOpen = RecordSaves::version($this->page);
        }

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
        } elseif ($draft instanceof PageDraft && $this->printOfRest($draft) !== $this->restOfDraftPrint
            && (string) $draft->saved_by !== (string) Filament::auth()->id()) {
            $this->restOfDraftBy = $this->nameOf($draft->savedBy);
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

    /**
     * Where visitors do not see the page, Save draft in its form changes the page itself, and nothing of it is in the
     * draft. Whoever puts the page live must have seen that too. Asked inside the transaction that does it.
     *
     * @throws PageDraftSavedMeanwhileException
     */
    protected function refuseUnseenPage(Page $page, Authenticatable $actor): void
    {
        // Somebody who is saving it this moment is waited for, and then counts.
        Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->toBase()->lockForUpdate()->value('id');

        if ($page->refresh()->publishVisibilityState() === PublishVisibilityStateEnum::published) {
            return;
        }

        foreach (RecordSaves::versionsAfter($page, $this->pageVersionOpen)->orderByDesc('aggregate_version')->lockForUpdate()->pluck('meta_data') as $version) {
            $editor = is_string($version) ? data_get(json_decode($version, true), CapellAggregateRoot::META_ACTOR_ID) : null;

            // What nobody was signed in for, such as a scheduled job, is no colleague's.
            if ((is_int($editor) || is_string($editor)) && (string) $editor !== (string) $actor->getAuthIdentifier()) {
                $this->pageSavedBy = $this->nameOf($actor instanceof Model ? $actor->newQuery()->find($editor) : null);

                throw new PageDraftSavedMeanwhileException(PageDraft::of($page));
            }
        }
    }

    /** Says who changed what this person has not seen, and lets them look at it. What they typed is not saved, so that comes first. */
    protected function tellWhoChangedIt(?PageDraft $draft): void
    {
        $isUnseen = $this->pageSavedBy !== null || $this->draftHasUnseenWords();
        $by = $this->pageSavedBy ?? $this->restOfDraftBy;
        $canLook = $isUnseen && ! $this->hasUnsavedChanges() && $this->page instanceof Page;

        Notification::make('page-not-saved')
            ->title(match (true) {
                $this->pageSavedBy !== null => (string) __('capell-layout-builder::message.page_saved_meanwhile', ['name' => e($by)]),
                $isUnseen && $by !== null => (string) __('capell-admin::page_drafts.saved_meanwhile', ['name' => e($by)]),
                default => e($this->draftMovedOn($draft)),
            })
            ->body(match (true) {
                $canLook => (string) __('capell-layout-builder::message.look_at_changes_first'),
                $isUnseen => (string) __('capell-layout-builder::message.draft_has_unseen_words'),
                default => null,
            })
            ->actions($canLook ? [
                Action::make('lookAtChanges')
                    ->label(__('capell-layout-builder::message.look_at_changes'))
                    ->button()
                    ->url(VisualEditorPage::getUrl(['record' => $this->page])),
            ] : [])
            ->warning()
            ->persistent()
            ->send();
    }

    /** Before the editor is drawn, so that the page around it hears of the save. */
    protected function keepPageDraft(): void
    {
        // Text that is set back to what visitors see is no change here, and the page form's part has to hear of it all the same.
        resolve(EditorDraftWorld::class)->keep(fn (?array $part) => $this->storePageDraft($part), $this->widgetKeysOnScreen(), always: $this->savedPageText !== []);
    }

    protected function leavePageDraft(): void
    {
        ['changed' => $changed, 'part' => $part] = resolve(EditorDraftWorld::class)->leave($this->widgetKeysOnScreen());

        if ($changed || $this->savedPageText !== []) {
            $this->storePageDraft($part);
        }
    }

    /** @param  array{layout: int, rows: array<string, array<int, array{was: array<string, bool|float|int|string|null>|null, now: array<string, bool|float|int|string|null>|null}>>, headline: array<int, array<string, array{was: mixed, now: mixed, inForm?: true}>>}|null  $part */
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

        $hasSeenTheRest = ! $this->draftHasUnseenWords();

        try {
            $draft = SaveEditorDraftAction::run($this->page, $actor, $part, $this->pageDraftRevision, $this->savedPageText);
        } catch (PageDraftSavedMeanwhileException $exception) {
            $this->tellDraftWasNotSaved($this->draftMovedOn($exception->draft));

            return;
        } catch (AuthorizationException $exception) {
            $this->tellDraftWasNotSaved($exception->getMessage());

            return;
        }

        $this->savedPageText = [];
        $this->pageDraftRevision = $draft?->revision;
        // Read earlier in this request, before there was a draft: the bar would go on offering Save.
        unset($this->pageSaving);

        if ($hasSeenTheRest) {
            // This person's own text, in the page form's part, is not somebody else's.
            $this->restOfDraftPrint = $this->printOfRest($draft);
        }

        $this->pageDraftPrint = $this->printOf($draft?->part(EditorDraftPart::KEY));
        $this->dispatch('capell-layout-builder-page-draft-saved', revision: $this->pageDraftRevision);
        $this->tellPageForm();
    }

    private function draftMovedOn(?PageDraft $draft): string
    {
        return $draft instanceof PageDraft
            ? (string) __('capell-admin::page_drafts.saved_meanwhile', ['name' => $this->nameOf($draft->savedBy)])
            : (string) __('capell-admin::page_drafts.gone_meanwhile');
    }

    private function nameOf(mixed $person): string
    {
        $name = data_get($person, 'name');

        return is_string($name) && $name !== '' ? $name : (string) __('capell-admin::page_drafts.deleted_account');
    }

    private function tellDraftWasNotSaved(string $reason): void
    {
        Notification::make('page-draft-not-saved')
            ->title(e($reason))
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
