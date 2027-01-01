<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Admin;

use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Override;

/** Offers the full-screen visual editor as the place to edit a page, and opens a page built from sections in it first. */
final class VisualEditorPageEditorProvider implements PageWordsEditor
{
    #[Override]
    public function urlFor(Page $page): ?string
    {
        return VisualEditorPage::offersEditorFor($page) ? VisualEditorPage::urlFor($page) : null;
    }

    /** The visual editor saves the layout, which records who saved it; an installer or console save names no one. */
    #[Override]
    public function editedByPerson(Page $page): bool
    {
        return VisualEditorPage::layoutFor($page)?->getAttribute('updated_by') !== null;
    }

    #[Override]
    public function holdsWordsOf(Page $page): bool
    {
        // Resolved for each call: what was read belongs to one request.
        return resolve(PageWordsAreInSections::class)->check($page);
    }

    #[Override]
    public function wordsNotice(): string
    {
        return __('capell-layout-builder::generic.page_text');
    }

    #[Override]
    public function buttonLabel(): string
    {
        // The editor stands in the page form, so nobody has to be sent to it.
        return '';
    }
}
