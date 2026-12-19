<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\PageResourcePageExtender;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Filament\Resources\Pages\PageRegistration;
use Override;

/** Adds the full-screen visual editor to the page resource's routes. */
final class VisualEditorPageResourcePageExtender implements PageResourcePageExtender
{
    /** @return array<string, PageRegistration> */
    #[Override]
    public function getPages(): array
    {
        return [
            VisualEditorPage::NAME => VisualEditorPage::route('/{record}/visual-editor'),
        ];
    }
}
