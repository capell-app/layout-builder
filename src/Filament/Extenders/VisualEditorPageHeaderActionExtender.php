<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\PageHeaderActionExtender;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * The page editor's "Visual editor" button. It shows only on a page whose form
 * offers its layout, to someone who may change that layout, and opens the
 * full-screen editor.
 */
final class VisualEditorPageHeaderActionExtender implements PageHeaderActionExtender
{
    public const string ACTION = 'openVisualEditor';

    /** @return array<int, Action> */
    #[Override]
    public function actions(): array
    {
        return [
            Action::make(self::ACTION)
                ->label(__('capell-layout-builder::button.visual_editor'))
                ->icon(Heroicon::OutlinedPaintBrush)
                ->color('gray')
                ->visible(fn (?Model $record = null): bool => VisualEditorPage::offersEditorFor($record))
                ->url(fn (?Model $record = null): ?string => $record instanceof Page
                    ? VisualEditorPage::urlFor($record)
                    : null),
        ];
    }
}
