<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\EventSourcing\Actions\RecordPageChangeAction;
use Capell\Core\EventSourcing\Support\PageChangeNote;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Support\Rollback\EditorChangeNote;
use Closure;

/** Every save in the visual editor is one version in the History of the page it was made from. */
trait KeepsEditsInHistory
{
    /** Saves call each other: a press is one version, whichever of them it starts with. */
    private bool $isKeepingEditInHistory = false;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @return TResult
     */
    private function keepInHistory(Closure $save): mixed
    {
        $this->refuseSaveOverAnotherDraft();
        $page = $this->page;

        // A draft is one version, when it is published.
        if ($this->savesInPageDraft) {
            return $save();
        }

        // Before Core could keep a change that does not save the page, the save goes on as it did.
        if ($this->isKeepingEditInHistory || ! $page instanceof Page || ! class_exists(RecordPageChangeAction::class)) {
            return $save();
        }

        $this->isKeepingEditInHistory = true;

        try {
            return RecordPageChangeAction::run($page, $save, static fn (array $before, array $after): PageChangeNote => resolve(EditorChangeNote::class)->for($page, $before, $after));
        } finally {
            $this->isKeepingEditInHistory = false;
        }
    }
}
