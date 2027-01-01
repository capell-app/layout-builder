<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\LayoutBuilder\Actions\Mutations\PushLayoutMutationSnapshotAction;
use Capell\LayoutBuilder\Data\LayoutBuilderStateData;

/**
 * One action is one step for Undo, however many changes it makes. The layout is looked at when the browser's call
 * begins, and the first change that is reported with layoutUpdated() keeps that as the step. No action does it itself.
 */
trait KeepsOneUndoStepPerAction
{
    private ?LayoutBuilderStateData $layoutBeforeAction = null;

    /** The service provider calls this before every call from the browser, events included. */
    public function beginLayoutAction(): void
    {
        $this->layoutBeforeAction = $this->layoutState();
    }

    private function keepUndoStep(): void
    {
        $before = $this->layoutBeforeAction;

        // Ticking an item is no change to the layout. The order of areas and items is, so it counts here.
        if (! $before instanceof LayoutBuilderStateData
            || ($before->containers === ($this->containers ?? []) && $before->assets === $this->assets)) {
            return;
        }

        $history = PushLayoutMutationSnapshotAction::run($before, $this->layoutUndoSnapshots);
        $this->layoutUndoSnapshots = $history->undoSnapshots;
        $this->layoutRedoSnapshots = $history->redoSnapshots;
        $this->layoutBeforeAction = null;
    }

    /** Undo and Redo travel along the steps, so they make none. */
    private function showLayoutStep(LayoutBuilderStateData $state): void
    {
        $this->layoutBeforeAction = null;
        $this->removedAssetRows = $state->removedAssetRows ?? $this->removedAssetRows;

        // An area that was removed or renamed is back under its own key, and a save refuses keys it does not know.
        foreach (array_keys($state->containers) as $containerKey) {
            $this->trackKnownContainerKey((string) $containerKey);
        }

        $this->applyLayoutState($state, markModified: true);
        $this->refreshLayoutChanges();
        $this->refreshLayoutDiagnostics();
        $this->refreshVisualPreview();
    }
}
