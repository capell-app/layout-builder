<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Models\PageDraft;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftHeadline;
use Capell\LayoutBuilder\Support\PageText;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;

/** The window for the page's own text, which a click on that text opens over the page. */
trait EditsPageText
{
    /** @var array<int, string> What the text was when the window was opened, by translation. */
    #[Locked]
    public array $pageTextVersion = [];

    /** @var array<int, array<string, mixed>> The text this request saved, for the page form's part of the draft. */
    protected array $savedPageText = [];

    public function pageText(): PageText
    {
        return new PageText($this);
    }

    /** Shows the words that wait in the page form's draft too, so that nobody writes over them unseen. */
    public function openPageText(Schema $schema): void
    {
        $this->pageTextVersion = $this->pageText()->version();

        foreach ($this->pageText()->waiting() as $path => $words) {
            data_set($this, $schema->getStatePath() . '.' . $path, $words);
        }

        if ($this->pageText()->isNewerInThePageForm()) {
            Notification::make('page-text-newer-in-form')
                ->title(__('capell-layout-builder::message.page_text_newer_in_form'))
                ->info()
                ->persistent()
                ->send();
        }
    }

    /** False, with the reason shown, when the text cannot be saved now. Nothing has been written then. */
    public function pageTextMayBeSaved(): bool
    {
        $this->pageText()->authorise();

        if ($this->refusesWhilePageIsHeld()) {
            return false;
        }

        if ($this->pageText()->version() !== $this->pageTextVersion) {
            Notification::make('page-text-not-saved')
                ->title(__('capell-layout-builder::message.page_text_changed'))
                ->warning()
                ->persistent()
                ->send();

            return false;
        }

        $this->takePageLock();

        return true;
    }

    public function pageTextWasSaved(): void
    {
        $page = $this->pageText()->authorise();
        $this->pageText()->saved($page);

        if (PageDraft::of($page)?->part(PageFormDraftPart::KEY) !== null) {
            $this->savedPageText = EditorDraftHeadline::textOf($page);
        }

        $this->markCanvasStale();
    }
}
