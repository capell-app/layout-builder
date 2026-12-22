<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\Models\Layout;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;

/**
 * Unsaved layout changes survive a closed tab or an expired session. They are kept per person, page and layout, and
 * offered back only while the saved layout is still the one they were made on.
 */
trait KeepsUnsavedLayoutDraft
{
    #[Locked]
    public bool $unsavedLayoutDraftAvailable = false;

    public function restoreUnsavedLayoutDraft(): void
    {
        $this->assertCanUpdateLayout();

        $draft = $this->restorableLayoutDraft();
        $this->unsavedLayoutDraftAvailable = false;

        if ($draft === null) {
            return;
        }

        $this->ensureLoaded();
        $this->rememberLayoutMutation();

        $this->containers = $draft['containers'];
        $this->assets = $draft['assets'];
        $this->originalAssets = $draft['originalAssets'];
        $this->rebuildLoadedContainerWidgets();
        $this->refreshLayoutChanges();
        $this->refreshLayoutDiagnostics();
        $this->layoutUpdated();
    }

    public function discardUnsavedLayoutDraft(): void
    {
        $this->assertCanEditLayout();

        $this->forgetUnsavedLayoutDraft();
    }

    protected function offerUnsavedLayoutDraft(): void
    {
        $draft = $this->canEditLayout() ? $this->restorableLayoutDraft() : null;
        $this->unsavedLayoutDraftAvailable = $draft !== null;

        // Changes carried over to a page's own copy are put back at once: the person asked for them to come along.
        if ($draft !== null && $draft['restoreOnOpen'] && ! $this->reorderIsLocked()) {
            $this->restoreUnsavedLayoutDraft();
        }
    }

    /**
     * Points the builder at a page's own copy of its layout and takes the unsaved changes along, so none of them is
     * lost or written to the layout the page used before.
     */
    protected function moveUnsavedLayoutDraftTo(Layout $copy): void
    {
        $previousKey = $this->unsavedLayoutDraftKey();
        // Changes from an earlier visit that have not been restored stay on offer.
        $earlier = $this->layoutModified ? null : $this->restorableLayoutDraft();

        $this->layout = $copy;
        $this->rememberLayoutVersion();

        if ($this->layoutModified) {
            $this->keepUnsavedLayoutDraft(restoreOnOpen: true);
        } elseif ($earlier !== null) {
            $this->containers = $earlier['containers'];
            $this->assets = $earlier['assets'];
            $this->originalAssets = $earlier['originalAssets'];
            $this->keepUnsavedLayoutDraft();
        }

        if ($previousKey !== null) {
            Cache::forget($previousKey);
        }
    }

    protected function keepUnsavedLayoutDraft(bool $restoreOnOpen = false): void
    {
        $key = $this->unsavedLayoutDraftKey();

        if ($key === null) {
            return;
        }

        $this->unsavedLayoutDraftAvailable = false;

        Cache::put($key, [
            'base' => $this->expectedLayoutUpdatedAt,
            'containers' => $this->containers ?? [],
            'assets' => $this->assets,
            // Saving finds removed assets by position, so the baseline must travel with the reordered state.
            'originalAssets' => $this->originalAssets ?? [],
            'restoreOnOpen' => $restoreOnOpen,
        ], now()->addDays(14));
    }

    protected function forgetUnsavedLayoutDraft(): void
    {
        $key = $this->unsavedLayoutDraftKey();

        if ($key !== null) {
            Cache::forget($key);
        }

        $this->unsavedLayoutDraftAvailable = false;
    }

    /** @return array{containers: array<string, array<string, mixed>>, assets: array<array-key, mixed>, originalAssets: array<array-key, mixed>, restoreOnOpen: bool}|null */
    private function restorableLayoutDraft(): ?array
    {
        $key = $this->unsavedLayoutDraftKey();
        $draft = $key === null ? null : Cache::get($key);

        if (! is_array($draft) || ($draft['base'] ?? null) !== $this->expectedLayoutUpdatedAt || ! is_array($draft['assets'] ?? null) || ! is_array($draft['originalAssets'] ?? null) || ! is_array($draft['containers'] ?? null)) {
            return null;
        }

        return [
            'containers' => $this->normalizeRestoredContainers($draft['containers']),
            'assets' => $draft['assets'],
            'originalAssets' => $draft['originalAssets'],
            'restoreOnOpen' => ($draft['restoreOnOpen'] ?? false) === true,
        ];
    }

    private function unsavedLayoutDraftKey(): ?string
    {
        $userId = Filament::auth()->id();

        $layoutId = $this->layout->getKey();
        $pageId = $this->page?->getKey() ?? 'none';

        if (! is_int($userId) && ! is_string($userId) || ! is_int($layoutId) && ! is_string($layoutId) || ! is_int($pageId) && ! is_string($pageId)) {
            return null;
        }

        return sprintf(
            'capell-layout-builder:unsaved-layout:%s:%s:%s',
            $userId,
            $layoutId,
            $pageId,
        );
    }
}
