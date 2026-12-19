<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Admin;

use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Override;

/** Offers the full-screen visual editor as the place to edit a page, such as the homepage on first run. */
final class VisualEditorPageEditorProvider implements PageEditorProvider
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
}
