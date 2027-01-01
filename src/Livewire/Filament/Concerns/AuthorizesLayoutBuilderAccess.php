<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Enums\LayoutBuilderEditorMode;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentAccess;
use Capell\LayoutBuilder\Support\LayoutBuilderConfiguration;
use Capell\LayoutBuilder\Support\LayoutOfOnePage;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;

trait AuthorizesLayoutBuilderAccess
{
    /**
     * Each widget on the screen asks whether the layout may be edited, so the answer is kept by layout for this request.
     * {@see self::assertCanUpdateLayout()} asks again before anything is changed.
     *
     * @var array<int, bool>
     */
    private array $layoutRights = [];

    public function canEditContent(): bool
    {
        return $this->canPerformLayoutBuilderAbility('editContent');
    }

    public function canEditLayout(): bool
    {
        return $this->mayEditLayouts() && ! $this->layoutNeedsPublishRight;
    }

    /**
     * Whether the words, pictures and links of this page's sections are open to somebody who may edit content, whatever
     * they may do with layouts. Only where they go in the page's draft: Publish asks again, row by row.
     */
    public function mayEditContentInDraft(): bool
    {
        return $this->savesInPageDraft && WidgetContentAccess::allows(Filament::auth()->user(), $this->page instanceof Model ? $this->page : null, $this->layout);
    }

    /** Whether this person may change the words, pictures and links of a widget and not its settings. */
    public function changesOnlyContentOf(Widget $widget): bool
    {
        $actor = Filament::auth()->user();

        return $this->mayEditContentInDraft()
            && (! $this->canEditLayout() || ! SharedWidgetAccess::canChange($actor, $widget))
            && WidgetContentAccess::reachesOnlyOwnSites($actor, $widget);
    }

    /** Before it is known which widget: the layout right, or the right to edit content in a draft. */
    public function assertCanChangeWidgets(): void
    {
        $this->mayEditContentInDraft() ? $this->assertCanUseLayoutBuilder() : $this->assertCanUpdateLayout();
    }

    /** Whoever may change the whole widget, or only its content. {@see self::changesOnlyContentOf()} tells them apart. */
    public function assertCanChangeWidget(Widget $widget): void
    {
        if ($this->changesOnlyContentOf($widget)) {
            $this->assertLayoutMatchesPageSite();

            return;
        }

        $this->assertCanUpdateLayout();
        $this->assertCanChangeSharedWidget($widget);
    }

    /** Published pages show this layout and this person may not publish them, so it is not theirs to change. */
    #[Computed]
    public function layoutNeedsPublishRight(): bool
    {
        return LayoutReviewGuard::requiresReview(Filament::auth()->user(), $this->layout);
    }

    /** Somebody who arranges layouts is told why this one is closed to them. Anybody else never could. */
    public function saysLayoutNeedsPublishRight(): bool
    {
        return $this->layoutNeedsPublishRight && $this->mayEditLayouts();
    }

    /** Somebody who arranges layouts on this page's site is told that this one is closed because other sites use it. */
    public function saysOtherSitesUseLayout(): bool
    {
        return ! $this->mayEditLayouts() && $this->mayGiveThePageAnotherLayout();
    }

    public function assertCanUpdateLayout(): void
    {
        $this->assertCanEditLayout();
        $this->assertChangesDoNotNeedReview();
        // The open page is one of the pages the layout is drawn on. The others count as well.
        LayoutReviewGuard::refuseUnreviewedChange(Filament::auth()->user(), $this->layout);
    }

    /** This layout stays as it is, so the pages that keep it do not matter. */
    public function assertCanGiveThePageAnotherLayout(): void
    {
        // Nor do the sites of those pages.
        $this->saysOtherSitesUseLayout() ? $this->assertLayoutMatchesPageSite() : $this->assertCanEditLayout();

        // It is written to the page itself at once, so the draft does not hold it back.
        if ($this->page instanceof Model && PageReviewGuard::requiresReview(Filament::auth()->user(), $this->page, includingStagedCopies: true)) {
            throw LayoutNeedsPublishRightException::forPage(PageReviewGuard::canStage($this->page));
        }
    }

    public function assertCanEditContent(): void
    {
        $actor = Filament::auth()->user();

        throw_if($actor === null, AuthenticationException::class);

        $this->assertLayoutMatchesPageSite();

        if ($this->page instanceof Model) {
            $this->authorizeLayoutBuilderAbility($actor, 'editContent', $this->page);

            return;
        }

        $this->authorizeLayoutBuilderAbility($actor, 'editContent', $this->layout);
    }

    /**
     * Outside the full-screen editor the builder writes the page's layout, widgets
     * and assets straight to the live rows, which no review stages, even from a
     * staged copy. So someone whose changes to a page visitors see go to review
     * cannot change them there. In the page's draft they can.
     * This asks about the open page only: a change to its layout goes through
     * {@see self::assertCanUpdateLayout()}, which asks about every page on it.
     */
    public function assertChangesDoNotNeedReview(): void
    {
        $actor = Filament::auth()->user();

        if ($this->page instanceof Model && LayoutReviewGuard::pageRequiresReview($actor, $this->page)) {
            throw LayoutNeedsPublishRightException::forPage(PageReviewGuard::canStage($this->page));
        }
    }

    /**
     * True while sections and widgets must keep their order: someone else holds the page, or the actor's changes go to
     * review. The canvas offers no drag then, and a drag already under way is refused when it is dropped.
     */
    protected function reorderIsLocked(): bool
    {
        return $this->pageIsHeldBySomeoneElse
            || ($this->page instanceof Model && LayoutReviewGuard::pageRequiresReview(Filament::auth()->user(), $this->page));
    }

    /**
     * Someone can take the page after this editor was drawn, so a move is checked again when it arrives.
     */
    protected function refuseReorderOfHeldPage(): bool
    {
        if (! $this->pageIsHeldBySomeoneElse) {
            return false;
        }

        Notification::make('layout-reorder-refused')
            ->title(__('capell-layout-builder::message.layout_reorder_refused_title'))
            ->body(__('capell-layout-builder::message.layout_reorder_page_locked'))
            ->warning()
            ->send();

        return true;
    }

    protected function assertCanUseLayoutBuilder(): void
    {
        $actor = Filament::auth()->user();

        throw_if($actor === null, AuthenticationException::class);

        $this->assertLayoutMatchesPageSite();

        if ($this->canEditContent() || $this->mayEditLayouts()) {
            return;
        }

        $this->assertCanEditLayout();
    }

    protected function assertCanEditLayout(): void
    {
        $actor = Filament::auth()->user();

        throw_if($actor === null, AuthenticationException::class);

        $this->assertLayoutMatchesPageSite();

        if ($this->page instanceof Model) {
            $this->authorizeLayoutBuilderAbility($actor, 'editLayout', $this->page);
        }

        $this->authorizeLayoutBuilderAbility($actor, 'editLayout', $this->layout);
    }

    protected function assertCanCreateLayoutPreset(Site $site): void
    {
        $actor = Filament::auth()->user();

        throw_if($actor === null, AuthenticationException::class);

        Gate::forUser($actor)->authorize('create', [LayoutPreset::class, $site]);
    }

    protected function assertCanApplyLayoutPreset(LayoutPreset $preset, Site $site): void
    {
        $actor = Filament::auth()->user();

        throw_if($actor === null, AuthenticationException::class);

        Gate::forUser($actor)->authorize('apply', [$preset, $site]);
    }

    protected function assertCanUpdateLayoutPreset(LayoutPreset $preset, ?Site $site): void
    {
        $actor = Filament::auth()->user();

        throw_if($actor === null, AuthenticationException::class);
        throw_unless($site instanceof Site, AuthorizationException::class);

        Gate::forUser($actor)->authorize('update', [$preset, $site]);
    }

    protected function assertLayoutMatchesPageSite(): void
    {
        if ($this->site instanceof Site) {
            throw_if($this->layout->hasAttribute('site_id')
            && $this->layout->site_id !== null
            && (int) $this->layout->site_id !== (int) $this->site->getKey(), AuthorizationException::class);
            throw_if($this->page instanceof Model
            && $this->page->hasAttribute('site_id')
            && $this->page->site_id !== null
            && (int) $this->page->site_id !== (int) $this->site->getKey(), AuthorizationException::class);
        }

        if (! $this->page instanceof Model) {
            return;
        }

        if (! $this->layout->hasAttribute('site_id') || $this->layout->site_id === null) {
            return;
        }

        if (! $this->page->hasAttribute('site_id') || $this->page->site_id === $this->layout->site_id) {
            return;
        }

        throw new AuthorizationException;
    }

    private function resolveInitialEditorMode(): string
    {
        $configuredMode = LayoutBuilderEditorMode::fromConfig(
            $this->configuredDefaultEditorMode(),
        );

        if ($configuredMode === LayoutBuilderEditorMode::ContentFirst && $this->canEditContent()) {
            return $configuredMode->value;
        }

        if ($configuredMode === LayoutBuilderEditorMode::LayoutFirst && $this->canEditLayout()) {
            return $configuredMode->value;
        }

        if ($this->canEditContent()) {
            return LayoutBuilderEditorMode::ContentFirst->value;
        }

        if ($this->canEditLayout()) {
            return LayoutBuilderEditorMode::LayoutFirst->value;
        }

        return $configuredMode->value;
    }

    private function configuredDefaultEditorMode(): string
    {
        $configuration = LayoutBuilderConfiguration::class;

        if (class_exists($configuration)) {
            return $configuration::defaultEditorMode();
        }

        $packageMode = config('capell-layout-builder.editor_mode.default');

        if (is_string($packageMode) && $packageMode !== '') {
            return $packageMode;
        }

        $legacyPackageMode = config('capell-layout-builder.editor_mode');

        if (is_string($legacyPackageMode) && $legacyPackageMode !== '') {
            return $legacyPackageMode;
        }

        $adminMode = config('capell-admin.layout_builder.default_editor_mode');

        return is_string($adminMode) && $adminMode !== ''
            ? $adminMode
            : LayoutBuilderEditorMode::ContentFirst->value;
    }

    /** The right to arrange layouts, whatever pages use this one. */
    private function mayEditLayouts(): bool
    {
        return $this->layoutRights[(int) $this->layout->getKey()] ??= $this->canPerformLayoutBuilderAbility('editLayout');
    }

    private function mayGiveThePageAnotherLayout(): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null
            && $this->page instanceof Model
            && $this->allowsLayoutBuilderAbility($actor, 'editLayout', $this->page)
            && $this->allowsLayoutBuilderAbility($actor, 'editLayout', LayoutOfOnePage::asItsOwn($this->layout, $this->page));
    }

    private function canPerformLayoutBuilderAbility(string $ability): bool
    {
        $actor = Filament::auth()->user();

        if ($actor === null) {
            return false;
        }

        if ($ability === 'editLayout' && $this->page instanceof Model) {
            return $this->allowsLayoutBuilderAbility($actor, $ability, $this->page)
                && $this->allowsLayoutBuilderAbility($actor, $ability, $this->layout);
        }

        $record = $this->page instanceof Model ? $this->page : $this->layout;

        return $this->allowsLayoutBuilderAbility($actor, $ability, $record);
    }

    private function allowsLayoutBuilderAbility(Authenticatable $actor, string $ability, Model $record): bool
    {
        $policy = Gate::getPolicyFor($record);

        if ($policy === null) {
            return true;
        }

        $resolvedAbility = method_exists($policy, $ability) ? $ability : 'update';

        return Gate::forUser($actor)->allows($resolvedAbility, $record);
    }

    private function authorizeLayoutBuilderAbility(Authenticatable $actor, string $ability, Model $record): void
    {
        $policy = Gate::getPolicyFor($record);

        if ($policy === null) {
            return;
        }

        $resolvedAbility = method_exists($policy, $ability) ? $ability : 'update';

        Gate::forUser($actor)->authorize($resolvedAbility, $record);
    }
}
