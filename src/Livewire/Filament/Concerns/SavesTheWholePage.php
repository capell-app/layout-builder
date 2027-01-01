<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Actions\Pages\CancelPageScheduleAction;
use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
use Capell\Admin\Actions\Pages\ResolvePageSavingAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Data\Pages\PageSavingData;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Admin\Support\Publishing\SavingMoment;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\Core\Actions\PageDrafts\DiscardPageDraftAction;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Actions\EditorDrafts\PublishEditorDraftAction;
use Capell\LayoutBuilder\Actions\EditorDrafts\SaveEditorDraftAction;
use Capell\LayoutBuilder\Actions\EditorDrafts\SetPageDatesAction;
use Capell\LayoutBuilder\Actions\ResolvePublicPageUrlAction;
use Capell\LayoutBuilder\Exceptions\PageItemsNotSavedException;
use Capell\LayoutBuilder\Exceptions\PageSaveAskedException;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Drawer\Utils;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The buttons of the full-screen editor's bar. Each of them goes through {@see self::savePageAs()}, which takes what is
 * typed in the panel and what was moved in the layout along: all of it is stored together, or nothing is and everything
 * stays on the screen as it was. The editor asks nobody whether something changed. It looks.
 *
 * Core decides which buttons somebody gets: {@see ResolvePageSavingAction}.
 */
trait SavesTheWholePage
{
    /** @var array<string, array{revision: int, print: string}> What each form of the panel held when it was filled. */
    #[Locked]
    public array $panelFilled = [];

    /**
     * What has to be answered before the page is saved for visitors, and how it was being saved.
     *
     * @var array{way: string, dates: array<string, string|null>, sentences: list<string>, accepted: list<string>, live: bool}|null
     */
    #[Locked]
    public ?array $saveQuestion = null;

    private bool $isSavingTheWholePage = false;

    #[Computed]
    public function pageSaving(): ?PageSavingData
    {
        return $this->fullScreen && $this->page instanceof Page
            ? ResolvePageSavingAction::run($this->page, Filament::auth()->user())
            : null;
    }

    /** What Cmd/Ctrl+S does. It never puts anything live that a press of Save would not. */
    public function savePageByShortcut(): void
    {
        if ($this->fullScreen && ! $this->savesInPageDraft) {
            $this->saveOutsideThePageDraft();

            return;
        }

        $way = $this->pageSaving?->shortcut();

        if ($way instanceof SaveButtonEnum) {
            $this->savePageAs($way);
        }
    }

    /**
     * Without a draft of ours the panel and the layout are stored where they are, each with its own checks: in a copy that an
     * extension keeps, and in the layout's own form. The one Save there takes both, and what is refused stays on the screen.
     */
    public function saveOutsideThePageDraft(): bool
    {
        $isTyped = $this->typedInPanel() !== [];

        return $this->saveTypedInPanel() && (($isTyped && ! $this->layoutModified) || $this->saveLayout(withNotifications: true));
    }

    /** False when something is refused. It says why and stays in the panel. */
    protected function saveTypedInPanel(): bool
    {
        $typed = $this->typedInPanel();

        try {
            return $typed === [] || $this->saveInspector(in_array('Words', $typed, true), in_array('Widget', $typed, true));
        } catch (ValidationException $validationException) {
            // The field that is refused can be out of sight, under a message that says the rest was saved.
            Notification::make()
                ->title(__('capell-layout-builder::message.panel_not_saved'))
                ->body($validationException->validator->errors()->first())
                ->danger()
                ->persistent()
                ->send();

            throw $validationException;
        }
    }

    /**
     * @param  array<string, string|null>  $dates
     * @param  list<string>  $agreed  the sentences somebody read and agreed to
     * @param  list<string>  $accepted  what changed on the live page, and may be replaced
     */
    protected function savePageAs(SaveButtonEnum|SaveMenuEnum $way, array $dates = [], array $agreed = [], array $accepted = []): bool
    {
        $page = $this->page;
        $actor = Filament::auth()->user();

        abort_unless($page instanceof Page && $actor instanceof User && $this->savesInPageDraft, 403);

        if (! $this->mayStillSaveAs($way)) {
            $this->tellNothingWasSaved((string) __('capell-admin::message.publication_change_refused'));

            return false;
        }

        $this->ensureLoaded();
        $before = $this->whatIsOnTheScreen();
        $uploads = $this->copyChosenFiles();
        $isDone = false;
        $this->isSavingTheWholePage = true;
        // The rest is kept in the draft beside the page.
        $writesPage = $way === SaveButtonEnum::SaveDraft ? $this->savesDraftInThePage() : $way !== SaveMenuEnum::SaveAsDraft;

        try {
            $this->refuseSaveOverAnotherDraft();

            if (! $this->storePanel() || ($this->layoutModified && ! $this->saveLayout())) {
                resolve(EditorDraftWorld::class)->takeBack($this->widgetKeysOnScreen());
                $this->putBackOnTheScreen($before);

                return false;
            }

            resolve(EditorDraftWorld::class)->keep(
                $writesPage ? $this->goingLive($way, $dates, $agreed, $accepted) : fn (?array $part, bool $changed) => $changed ? $this->showsDraft(SaveEditorDraftAction::run($page, $actor, $part, $this->pageDraftRevision)) : null,
                $this->widgetKeysOnScreen(),
                always: $writesPage,
            );
            $isDone = true;
        } catch (ValidationException|PageItemsNotSavedException $exception) {
            // The field that is refused says why. It can be out of sight.
            resolve(EditorDraftWorld::class)->takeBack($this->widgetKeysOnScreen());
            $this->putBackOnTheScreen($before);

            if ($exception instanceof ValidationException && ! array_key_exists('pageDraft', $exception->errors())) {
                $this->tellNothingWasSaved($exception->validator->errors()->first());
            }

            throw $exception;
        } catch (PageSaveAskedException $exception) {
            $this->putBackOnTheScreen($before);
            $this->askBeforeSaving($way, $dates, $exception->sentences, $accepted, isLiveChanged: false);

            return false;
        } catch (PageDraftNotPublishedException $exception) {
            $this->putBackOnTheScreen($before);

            if ($exception->changedSince === []) {
                $this->tellNothingWasSaved($exception->getMessage());

                return false;
            }

            $this->askBeforeSaving(
                $way,
                $dates,
                [(string) __('capell-admin::page_drafts.live_changed_body', ['changes' => implode(', ', array_unique($exception->changedSince))])],
                [...$accepted, ...array_keys($exception->changedSince)],
                isLiveChanged: true,
                agreed: $agreed,
            );

            return false;
        } catch (PageDraftSavedMeanwhileException $exception) {
            $this->putBackOnTheScreen($before);
            $this->tellWhoChangedIt($exception->draft);

            return false;
        } catch (AuthorizationException $exception) {
            // The panel can be stored by then, and would go in the draft under a message that says nothing was saved.
            resolve(EditorDraftWorld::class)->takeBack($this->widgetKeysOnScreen());
            $this->putBackOnTheScreen($before);
            $this->tellNothingWasSaved($exception->getMessage());

            return false;
        } finally {
            $this->isSavingTheWholePage = false;
            unset($this->pageSaving);
            $this->letGoOfCopies($uploads, putBack: ! $isDone);
        }

        if ($writesPage) {
            $this->showWhatIsStored();
        }

        $this->dispatch('capell-layout-builder-page-saved');
        $this->tellPageForm();

        // The page form goes on with its own save, and says so.
        if (! $this->inPageForm) {
            $this->tellPageWasSaved($way);
        }

        return true;
    }

    protected function asksBeforeSaving(): bool
    {
        return $this->saveQuestion !== null;
    }

    /** Whether the panel or the layout holds something that is stored nowhere yet. */
    protected function hasUnsavedChanges(): bool
    {
        return $this->layoutModified || $this->typedInPanel() !== [];
    }

    /** Where one press saves several things, they are not each announced: the page is. */
    protected function tellPartWasSaved(Notification $notification): void
    {
        if (! $this->isSavingTheWholePage) {
            $notification->send();
        }
    }

    /** Called when the forms are as somebody gets to see them, so that everything after it counts as typed. */
    protected function rememberFilledPanel(): void
    {
        foreach (['Words' => $this->inspectorWordsRevision, 'Widget' => $this->inspectorWidgetRevision] as $form => $revision) {
            if (($this->panelFilled[$form]['revision'] ?? null) !== $revision) {
                $this->panelFilled[$form] = ['revision' => $revision, 'print' => $this->printOfPanel($form)];
            }
        }
    }

    /** A tab that was open during an update does not say what its panel was filled with, so all of it counts as typed. */
    protected function countPanelOfOlderTabAsTyped(): void
    {
        if ($this->panelFilled === []) {
            $this->panelFilled = [
                'Words' => ['revision' => $this->inspectorWordsRevision, 'print' => ''],
                'Widget' => ['revision' => $this->inspectorWidgetRevision, 'print' => ''],
            ];
        }
    }

    /** Makes the page a draft again, as in the page form. The panel and the layout keep what is not saved. */
    protected function unpublishPage(): void
    {
        $page = $this->page;
        $actor = Filament::auth()->user();

        abort_unless($page instanceof Page && $actor instanceof User, 403);

        if (! $this->mayStillSaveAs(SaveMenuEnum::Unpublish)) {
            $this->tellNothingWasSaved((string) __('capell-admin::message.publication_change_refused'));

            return;
        }

        $this->changeDates(static fn (): bool => DB::transaction(static function () use ($page, $actor): bool {
            $isChanged = RevertRecordToDraftAction::run($page, $actor)->changed();

            if ($isChanged) {
                // It could not go live any more, and somebody would be told that it failed.
                PageDraft::of($page, lock: true)?->fill(['goes_live_at' => null, 'scheduled_by' => null])->save();
            }

            return $isChanged;
        }), (string) __('capell-admin::message.unpublished_notification'));
    }

    /** Takes the dates off. What was typed and the draft stay. */
    protected function cancelPageDates(): void
    {
        $page = $this->page;
        $actor = Filament::auth()->user();

        abort_unless($page instanceof Page && $actor instanceof User && $this->pageSaving?->line?->canChangeSchedule === true, 403);

        $this->changeDates(function () use ($page, $actor): bool {
            CancelPageScheduleAction::run($page, $actor);

            return true;
        }, (string) __('capell-admin::page_saving.schedule_cancelled'));
    }

    protected function sendPageForReview(): void
    {
        $page = $this->page;
        $actor = Filament::auth()->user();

        abort_unless($page instanceof Page && $actor instanceof User && $this->pageSaving?->offers(SaveButtonEnum::SendForReview) === true, 403);

        if ($this->hasUnsavedChanges() && ! $this->savePageAs(SaveButtonEnum::SaveDraft)) {
            return;
        }

        resolve(EditorDraftWorld::class)->outside(static fn () => resolve(PageApprovals::class)->sendForReview($page, $actor));
        unset($this->pageSaving);
        $this->dispatch('capell-layout-builder-page-saved');
    }

    /** @return array<string, string|null> the dates the page has now, for Change */
    protected function pageDates(): array
    {
        $page = $this->page;

        if (! $page instanceof Page) {
            return [];
        }

        $goesLive = $this->pageIsLive() ? PageDraft::of($page)?->goes_live_at : ($this->pageSaving?->standing === PageStandingEnum::Scheduled ? $page->visible_from : null);
        $comesDown = $page->visible_until;

        return [
            'goes_live_on' => $goesLive?->isFuture() === true ? $goesLive->toDateTimeString() : null,
            'comes_down_on' => $comesDown?->isFuture() === true ? $comesDown->toDateTimeString() : null,
        ];
    }

    protected function pageIsLive(): bool
    {
        return $this->pageSaving?->standing === PageStandingEnum::Live;
    }

    protected function pageWaitsForItsDate(): bool
    {
        return $this->pageSaving?->standing === PageStandingEnum::Scheduled;
    }

    /** What a save in the draft is answered with. A page that waits for its date goes live without what is only in the draft. */
    protected function savedInDraftSentence(): string
    {
        $page = $this->page;

        return $page instanceof Page && $page->visible_from !== null && $this->pageWaitsForItsDate()
            ? (string) __('capell-layout-builder::message.draft_misses_page_date', ['date' => SavingMoment::say($page->visible_from, ScheduleTime::zoneFor($page))])
            : (string) __('capell-admin::page_saving.draft_saved');
    }

    protected function discardPageDraft(): void
    {
        $page = $this->page;
        $actor = Filament::auth()->user();

        abort_unless($page instanceof Page && $actor instanceof User && $this->pageSaving?->line?->canDiscard === true, 403);

        try {
            $this->refuseSaveOverAnotherDraft();
            $this->refuseUnseenWords();
            $revision = $this->pageDraftRevision;
            resolve(EditorDraftWorld::class)->keep(static function () use ($page, $actor, $revision): void {
                if ($revision !== null) {
                    DiscardPageDraftAction::run($page, $actor, $revision);
                }
            }, always: true);
        } catch (PageDraftSavedMeanwhileException $pageDraftSavedMeanwhileException) {
            $this->tellWhoChangedIt($pageDraftSavedMeanwhileException->draft);

            return;
        } finally {
            unset($this->pageSaving);
        }

        $this->showsDraft(null);
        $this->restOfDraftPrint = null;
        $this->layoutUpdated(false);
        $this->showWhatIsStored();
        $this->dispatch('capell-layout-builder-page-saved');
        Notification::make('page-saved')->title(__('capell-admin::page_saving.discarded'))->success()->send();
    }

    /** What has to be known before the page changes for visitors, and is not said anywhere else on the screen. */
    protected function heldBySomeoneElseWarning(): ?string
    {
        $lock = $this->pageLockConflict();

        return $lock instanceof ContentLock
            ? (string) __('capell-layout-builder::message.publication_while_held', ['name' => ResolveContentLockHolderNameAction::run($lock->user)])
            : null;
    }

    /**
     * Somebody saved the page in the form around the editor: its draft is another one now, or gone.
     *
     * @param  string|null  $publishedRevision  the draft that the form has just put live, when it did
     */
    protected function goOnFromStoredPage(?string $publishedRevision = null): void
    {
        $isTyping = $this->hasUnsavedChanges();
        $part = $this->page instanceof Page ? PageDraft::of($this->page)?->part(EditorDraftPart::KEY) : null;
        $isAsOpened = $this->printOf($part) === $this->pageDraftPrint;
        // The form may say so and then be refused, and then the draft is still there.
        $isOwnDraftLive = $part === null && $publishedRevision !== null && $publishedRevision === $this->pageDraftRevision;

        // Somebody else saved or published in an editor meanwhile. What is typed here was not written on that, so the next save says so.
        if ($isTyping && ! $isAsOpened && ! $isOwnDraftLive) {
            return;
        }

        resolve(EditorDraftWorld::class)->abandon();
        $this->whyDraftIsNotTheOpenedOne = null;
        $this->showPageDraft(isOpening: true);

        // What somebody typed while the form was being saved stays, and is saved on the page as it is now.
        if (! $isTyping) {
            $this->showWhatIsStored();
            $this->markCanvasStale();
        } elseif ($isOwnDraftLive) {
            // The form has just put this editor's own draft live: the layout on the screen is the one that is stored now.
            $this->rememberLayoutVersion();
        }
    }

    /** @param  Closure(): bool  $change */
    private function changeDates(Closure $change, string $done): void
    {
        try {
            $refusal = resolve(EditorDraftWorld::class)->outside($change) ? null : (string) __('capell-admin::message.publication_change_refused');
        } catch (PageDraftSavedMeanwhileException $exception) {
            $refusal = $this->draftMovedOn($exception->draft);
        } catch (PageDraftNotPublishedException|AuthorizationException $exception) {
            $refusal = $exception->getMessage();
        }

        $this->page?->refresh();
        unset($this->pageSaving);

        if ($refusal !== null) {
            $this->tellNothingWasSaved($refusal);

            return;
        }

        $this->dispatch('capell-layout-builder-page-saved');
        Notification::make('page-saved')->title($done)->success()->send();
    }

    /**
     * @param  array<string, string|null>  $dates
     * @param  list<string>  $agreed
     * @param  list<string>  $accepted
     * @return Closure(array<array-key, mixed>|null, bool): void
     */
    private function goingLive(SaveButtonEnum|SaveMenuEnum $way, array $dates, array $agreed, array $accepted): Closure
    {
        return function (?array $part, bool $changed) use ($way, $dates, $agreed, $accepted): void {
            $page = $this->page;
            $actor = Filament::auth()->user();

            abort_unless($page instanceof Page && $actor instanceof User, 403);

            $this->refuseUnseenWords();

            // Nothing was changed and nothing waits: a version that says nothing would only fill the History.
            if (! $changed && $this->pageDraftRevision === null && in_array($way, [SaveButtonEnum::Save, SaveButtonEnum::SaveDraft], true)) {
                return;
            }

            $saveFirst = function () use ($page, $actor, $part, $changed, $way, $agreed): ?string {
                if ($way !== SaveButtonEnum::SaveDraft) {
                    $this->refuseUnseenPage($page, $actor);
                }

                $draft = $changed ? SaveEditorDraftAction::run($page, $actor, $part, $this->pageDraftRevision) : PageDraft::of($page);
                $sentences = $this->toKnowBefore($way, $draft);

                throw_if(array_diff($sentences, $agreed) !== [], PageSaveAskedException::class, $sentences);

                return $changed ? $draft?->revision : $this->pageDraftRevision;
            };

            if ($way === SaveMenuEnum::Schedule) {
                SetPageDatesAction::run($page, $actor, $this->pageDraftRevision, $this->moment($dates['goes_live_on'] ?? null), $this->moment($dates['comes_down_on'] ?? null), $saveFirst);
            } elseif ($way === SaveButtonEnum::SaveDraft) {
                PublishEditorDraftAction::run($page, $actor, $this->pageDraftRevision, $accepted, makesVisible: false, saveFirst: $saveFirst, afterwards: fn () => $this->refuseUnlessDraftGoesInThePage($page, $actor));
            } else {
                PublishEditorDraftAction::run($page, $actor, $this->pageDraftRevision, $accepted, saveFirst: $saveFirst);
            }

            $this->showsDraft($draft = PageDraft::of($page));
            $this->restOfDraftPrint = $this->printOfRest($draft);
        };
    }

    /**
     * Whether Save draft writes the page itself, as in the page form: nobody sees it yet, and it goes live with the words at
     * its date. That takes the right to publish. Words of a colleague this person has not seen stay in the draft.
     */
    private function savesDraftInThePage(): bool
    {
        $page = $this->page;
        $actor = Filament::auth()->user();

        return $page instanceof Page && $actor instanceof User && $this->pageWaitsForItsDate()
            && PageReviewGuard::mayPublish($actor, $page) && ! $this->draftHasUnseenWords();
    }

    /** The page is locked by now. Its date can have come, or the right gone, since the save began. */
    private function refuseUnlessDraftGoesInThePage(Page $page, User $actor): void
    {
        $stored = $page->refresh();

        throw_unless(PageReviewGuard::mayPublish($actor, $stored), AuthorizationException::class, (string) __('capell-admin::message.publish_not_allowed'));
        throw_unless($stored->publishVisibilityState() === PublishVisibilityStateEnum::scheduled, PageDraftNotPublishedException::class, (string) __('capell-admin::message.publication_change_refused'));
    }

    private function moment(?string $date): ?CarbonImmutable
    {
        return blank($date) ? null : CarbonImmutable::parse($date);
    }

    /** @return list<string> */
    private function toKnowBefore(SaveButtonEnum|SaveMenuEnum $way, ?PageDraft $draft): array
    {
        $page = $this->page;

        if (! $page instanceof Page) {
            return [];
        }

        $others = $draft instanceof PageDraft ? resolve(PageDraftParts::class)->otherPages($page, $draft) : [];

        return array_values(array_filter([
            $this->openWorkspaceWarning($way),
            match (true) {
                $others === [] => null,
                in_array($way, [SaveMenuEnum::Schedule, SaveButtonEnum::SaveDraft], true) && ! $this->pageIsLive() => (string) __('capell-layout-builder::message.draft_changes_other_pages_now', ['pages' => $this->shortList($others)]),
                default => (string) __('capell-admin::page_drafts.other_pages', ['pages' => $this->shortList($others)]),
            },
            $this->heldBySomeoneElseWarning(),
            in_array($way, [SaveButtonEnum::Save, SaveButtonEnum::SaveDraft], true) ? null : SetupAdviceWarning::for($page),
        ]));
    }

    /**
     * Somebody with a workspace open in preview can take Save for a save into it. A workspace holds no widgets, so what is
     * changed here cannot wait there; a draft can keep it from visitors.
     */
    private function openWorkspaceWarning(SaveButtonEnum|SaveMenuEnum $way): ?string
    {
        if ($way !== SaveButtonEnum::Save || ! $this->pageIsLive()) {
            return null;
        }

        $handler = app()->bound('capell.workspace.page-draft-handler') ? resolve('capell.workspace.page-draft-handler') : null;
        $open = is_object($handler) && is_callable([$handler, 'openWorkspaceFor']) ? $handler->openWorkspaceFor($this->page) : null;

        return is_array($open) && is_string($open['name'] ?? null)
            ? (string) __('capell-layout-builder::message.workspace_open_save_is_live', ['name' => $open['name']])
            : null;
    }

    /**
     * @param  array<string, string|null>  $dates
     * @param  list<string>  $sentences
     * @param  list<string>  $accepted
     * @param  list<string>  $agreed
     */
    private function askBeforeSaving(SaveButtonEnum|SaveMenuEnum $way, array $dates, array $sentences, array $accepted, bool $isLiveChanged, array $agreed = []): void
    {
        $this->saveQuestion = ['way' => $way->value, 'dates' => $dates, 'sentences' => [...$agreed, ...$sentences], 'accepted' => $accepted, 'live' => $isLiveChanged];

        // Something else can come up while the first question is answered. The window stays open then and says that.
        if ($this->getMountedAction()?->getName() !== 'answerSaveQuestion') {
            $this->replaceMountedAction('answerSaveQuestion');
        }
    }

    /** The page can have changed since the buttons were drawn, and the editor's own small windows can have made a draft. */
    private function mayStillSaveAs(SaveButtonEnum|SaveMenuEnum $way): bool
    {
        $saving = $this->pageSaving;

        return $saving instanceof PageSavingData && ($saving->offers($way) || match ($way) {
            // The line about the date has Change then, in place of Schedule in the menu.
            SaveMenuEnum::Schedule => $saving->line?->canChangeSchedule === true,
            SaveButtonEnum::Save => $saving->standing === PageStandingEnum::Live && $saving->offers(SaveButtonEnum::Publish),
            SaveMenuEnum::SaveAsDraft => $saving->offers(SaveButtonEnum::SaveDraft),
            SaveButtonEnum::SaveDraft => $saving->offers(SaveMenuEnum::SaveAsDraft),
            default => false,
        });
    }

    private function storePanel(): bool
    {
        $typed = $this->typedInPanel();

        return $typed === [] || $this->storeInspector(in_array('Words', $typed, true), in_array('Widget', $typed, true));
    }

    /** @return list<'Words'|'Widget'> the forms of the panel that somebody typed in since they were filled */
    private function typedInPanel(): array
    {
        if ($this->inspectorWidgetId === null) {
            return [];
        }

        $isTyped = fn (string $form, int $revision): bool => ($this->panelFilled[$form]['revision'] ?? null) === $revision && $this->panelFilled[$form]['print'] !== $this->printOfPanel($form);

        return array_values(array_filter([
            $this->inspectorAssetIndex !== null && $isTyped('Words', $this->inspectorWordsRevision) ? 'Words' : null,
            $this->inspectorWidgetData !== null && $isTyped('Widget', $this->inspectorWidgetRevision) ? 'Widget' : null,
        ]));
    }

    /**
     * Storing a form deletes the files that were chosen in it. When the save is refused, or waits for an answer, they are
     * still needed.
     *
     * @return list<string>
     */
    private function copyChosenFiles(): array
    {
        $files = [];
        $data = [$this->inspectorWordsData, $this->inspectorWidgetData];
        array_walk_recursive($data, static function (mixed $value) use (&$files): void {
            if ($value instanceof TemporaryUploadedFile && $value->exists()) {
                $files[] = (string) FileUploadConfiguration::path($value->getFilename(), false);
            }
        });

        foreach ($files as $file) {
            FileUploadConfiguration::storage()->copy($file, $file . '.kept');
        }

        return $files;
    }

    /** @param  list<string>  $files */
    private function letGoOfCopies(array $files, bool $putBack): void
    {
        $storage = FileUploadConfiguration::storage();

        foreach ($files as $file) {
            if ($putBack && ! $storage->exists($file)) {
                $storage->copy($file . '.kept', $file);
            }

            $storage->delete($file . '.kept');
        }
    }

    private function printOfPanel(string $form): string
    {
        $plain = static function (mixed $value) use (&$plain): mixed {
            if (is_array($value)) {
                ksort($value);

                return array_map($plain, $value);
            }

            return $value instanceof TemporaryUploadedFile ? $value->getFilename() : $value;
        };

        return hash('xxh128', json_encode($plain($form === 'Words' ? $this->inspectorWordsData : $this->inspectorWidgetData), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function whatIsOnTheScreen(): array
    {
        return array_filter(
            Utils::getPublicPropertiesDefinedOnSubclass($this),
            static fn (mixed $value, string $name): bool => ! $value instanceof Model && $name !== 'mountedActions',
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** @param  array<string, mixed>  $before */
    private function putBackOnTheScreen(array $before): void
    {
        foreach ($before as $name => $value) {
            $this->{$name} = $value;
        }

        $this->page?->refresh();
        $this->layout->refresh();
        $this->rebuildLoadedContainerWidgets();
        $this->cacheSchema('inspectorWordsForm');
        $this->cacheSchema('inspectorWidgetForm');

        // Saving the layout let go of the copy that survives a closed tab.
        if ($this->layoutModified) {
            $this->keepUnsavedLayoutDraft();
        }
    }

    /** The editor goes on from the page as it is stored. The panel stays open. */
    private function showWhatIsStored(): void
    {
        $this->page?->refresh();
        $this->reload();
        $this->rememberLayoutVersion();
        $this->layoutUndoSnapshots = [];
        $this->layoutRedoSnapshots = [];
        $widget = $this->inspectorWidget();

        if (! $widget instanceof Widget) {
            $this->closeInspectorWidget();
        } else {
            $words = $this->inspectorWordsRecord();

            if ($words instanceof WidgetAsset) {
                $this->fillInspectorWords((int) $this->inspectorAssetIndex, $words);
            } else {
                $this->closeInspectorWords();
            }

            if ($this->inspectorWidgetData !== null) {
                $this->fillInspectorWidget($widget);
                $this->inspectorWidgetRevision++;
            }
        }

        $this->markCanvasStale();
        $this->refreshVisualPreview();
    }

    private function showsDraft(?PageDraft $draft): void
    {
        $this->pageDraftRevision = $draft?->revision;
        $this->pageDraftPrint = $this->printOf($draft?->part(EditorDraftPart::KEY));
    }

    private function tellPageWasSaved(SaveButtonEnum|SaveMenuEnum $way): void
    {
        // Only what went live can be looked at.
        $address = in_array($way, [SaveButtonEnum::Save, SaveButtonEnum::Publish], true) && $this->page instanceof Page
            ? ResolvePublicPageUrlAction::run($this->page)
            : null;

        Notification::make('page-saved')
            ->title((string) match ($way) {
                SaveButtonEnum::SaveDraft, SaveMenuEnum::SaveAsDraft => $this->savedDraftSentence(),
                SaveButtonEnum::Save => __('capell-admin::page_saving.saved_live'),
                SaveMenuEnum::Schedule => __('capell-admin::page_saving.scheduled'),
                default => __('capell-admin::message.published_notification'),
            })
            ->success()
            ->actions($address === null ? [] : [
                Action::make('viewPage')
                    ->label(__('capell-admin::button.view_page'))
                    ->button()
                    ->url($address, shouldOpenInNewTab: true),
            ])
            ->send();

        // The theme is the whole site's and has its own Save, which somebody can miss after this message.
        if ($this->themeModified) {
            Notification::make('theme-still-unsaved')
                ->title((string) __('capell-layout-builder::message.theme_still_unsaved'))
                ->warning()
                ->persistent()
                ->send();
        }
    }

    private function savedDraftSentence(): string
    {
        $page = $this->page;
        $draft = $page instanceof Page ? PageDraft::of($page) : null;

        if ($draft instanceof PageDraft && $this->pageWaitsForItsDate()) {
            return $this->savedInDraftSentence();
        }

        // Without a draft, what was saved is in the page and waits for the page's own date.
        $goesLive = $page instanceof Page && $this->pageWaitsForItsDate() ? $page->visible_from : $draft?->goes_live_at;

        return $page instanceof Page && $goesLive?->isFuture() === true
            ? (string) __('capell-admin::page_saving.dated_draft_saved', ['date' => SavingMoment::say($goesLive, ScheduleTime::zoneFor($page))])
            : (string) __('capell-admin::page_saving.draft_saved');
    }

    private function tellNothingWasSaved(string $reason, ?string $whatNow = null): void
    {
        Notification::make('page-not-saved')->title($reason)->body($whatNow)->warning()->persistent()->send();
    }

    /** @param  list<string>  $names */
    private function shortList(array $names): string
    {
        $more = count($names) - 6;

        return implode(', ', array_slice($names, 0, 6)) . ($more > 0 ? ' ' . trans_choice('capell-layout-builder::message.and_more', $more, ['count' => $more]) : '');
    }
}
