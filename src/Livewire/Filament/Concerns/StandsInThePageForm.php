<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Livewire\Attributes\On;

/**
 * The visual editor in the Layout tab of the page form. The form around it has the one Save. Before the form saves, the
 * editor puts what is only on its screen in the page's draft, and the form then saves or publishes the whole draft.
 */
trait StandsInThePageForm
{
    /** False when something is refused. It says why, and the form does not save then. */
    public function keepForPageForm(): bool
    {
        abort_unless($this->inPageForm && $this->savesInPageDraft, 403);

        return ! $this->hasUnsavedChanges() || $this->savePageAs(SaveMenuEnum::SaveAsDraft);
    }

    /** The form saved or published the page, so the editor goes on from what is stored now. */
    #[On('page-editor-saved')]
    public function pageWasSavedInForm(int $pageId, ?string $publishedRevision = null): void
    {
        if (! $this->inPageForm || ! $this->page instanceof Page || (int) $this->page->getKey() !== $pageId) {
            return;
        }

        $this->goOnFromStoredPage($publishedRevision);
    }

    public function newTabUrl(): ?string
    {
        return $this->inPageForm && $this->page instanceof Page
            ? VisualEditorPage::urlFor($this->page, $this->inspectorContainerKey, $this->inspectorWidgetIndex)
            : null;
    }

    protected function tellPageForm(): void
    {
        if ($this->inPageForm && $this->page instanceof Page && $this->pageDraftRevision !== null) {
            $this->dispatch('page-draft-saved-in-editor', pageId: (int) $this->page->getKey(), revision: $this->pageDraftRevision);
        }
    }
}
