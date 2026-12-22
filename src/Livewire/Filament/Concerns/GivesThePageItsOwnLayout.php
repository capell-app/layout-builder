<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Actions\GiveThePageItsOwnLayoutAction;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * "Use on this page only", beside the full-screen editor's shared layout note. It copies the saved layout, points this
 * page at the copy and reopens the editor on it. Unsaved layout changes go with the page, still unsaved, so they never
 * land on the layout the other pages keep.
 */
trait GivesThePageItsOwnLayout
{
    public function useLayoutOnThisPageOnlyAction(): Action
    {
        return Action::make('useLayoutOnThisPageOnly')
            ->label(__('capell-layout-builder::button.use_layout_on_this_page_only'))
            ->color('primary')
            ->size(Size::Small)
            ->link()
            ->modalWidth(Width::Medium)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => $this->pageOnlyLayoutConfirmation())
            ->modalSubmitActionLabel(__('capell-layout-builder::button.make_copy_for_this_page'))
            ->visible(fn (): bool => $this->canGiveThePageItsOwnLayout())
            ->disabled(fn (): bool => $this->pageIsHeldBySomeoneElse)
            ->action(fn () => $this->giveThePageItsOwnLayout());
    }

    private function canGiveThePageItsOwnLayout(): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null
            && $this->fullScreen
            && $this->page instanceof Page
            && $this->layoutIsSharedWithOtherPages
            && $this->canEditLayout()
            && ! PageReviewGuard::requiresReview($actor, $this->page, includingStagedCopies: true)
            // The copy is a new layout, so it also takes the right to add one.
            && (Gate::getPolicyFor(Layout::class) === null || Gate::forUser($actor)->allows('create', Layout::class));
    }

    private function pageOnlyLayoutConfirmation(): string
    {
        $lines = [__('capell-layout-builder::message.page_only_layout_confirmation')];

        if ($this->layoutModified) {
            $lines[] = __('capell-layout-builder::message.page_only_layout_unsaved');
        }

        if ($this->inspectorWidgetId !== null) {
            $lines[] = __('capell-layout-builder::message.page_only_layout_open_widget');
        }

        return implode(' ', array_filter($lines, is_string(...)));
    }

    private function giveThePageItsOwnLayout(): void
    {
        $page = $this->page;

        abort_unless($page instanceof Page && $this->canGiveThePageItsOwnLayout(), 403);
        $this->assertCanUpdateLayout();
        $this->assertPageIsNotHeldBySomeoneElse();

        // Theme changes are not part of the layout, so reopening the editor would drop them.
        if ($this->themeModified()) {
            Notification::make('page-only-layout-theme-unsaved')
                ->body(__('capell-layout-builder::message.page_only_layout_theme_unsaved'))
                ->warning()
                ->send();

            return;
        }

        $this->ensureLoaded();
        $this->takePageLock();

        try {
            $copy = GiveThePageItsOwnLayoutAction::run(
                $this->layout,
                $page,
                $this->expectedLayoutUpdatedAt === null ? null : CarbonImmutable::parse($this->expectedLayoutUpdatedAt),
            );
        } catch (LogicException $logicException) {
            $this->failSave('layoutConflict', $logicException->getMessage());

            return;
        }

        $this->moveUnsavedLayoutDraftTo($copy);
        session()->put(VisualEditorPage::OWN_LAYOUT_NOTICE, $page->getKey());

        // Set the flag and navigate in one script, so the browser's "Leave site?" prompt cannot fire first.
        $this->js(sprintf(
            'window.capellLayoutBuilderLeaveConfirmed = true; window.location.href = %s;',
            json_encode(VisualEditorPage::urlFor($page), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ));
    }
}
