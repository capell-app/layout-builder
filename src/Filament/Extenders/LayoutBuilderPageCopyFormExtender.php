<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\PageCopyFormExtender;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Actions\CopyPicturesOfPageItemsAction;
use Capell\LayoutBuilder\Actions\GiveTheCopyItsOwnLayoutAndTextsAction;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Override;

/** In the window that copies a page: whether the copy gets a layout and texts of its own, or shares those of the original. */
final class LayoutBuilderPageCopyFormExtender implements PageCopyFormExtender
{
    public const string FIELD = 'layout_builder_own_layout';

    #[Override]
    public function fields(Page $original): array
    {
        // Somebody who may not choose a layout has no field for it, and the copy keeps the original's.
        $keepsItsLayout = static fn (Get $get): bool => $original->layout_id !== null
            && (blank($get('layout_id')) || self::isSame($get('layout_id'), $original->layout_id));

        // A layout is not held back in a workspace, so a copy made there would put one in the list before it is published.
        if (PageReviewGuard::stagesNewRecords()) {
            return $original->layout_id === null ? [] : [
                Text::make((string) __('capell-layout-builder::generic.page_copy_shared_workspace'))->visible($keepsItsLayout),
            ];
        }

        return [
            Toggle::make(self::FIELD)
                ->label(__('capell-layout-builder::generic.page_copy_own_layout'))
                ->helperText(static fn (Get $get): string => (string) ($get(self::FIELD)
                    ? __('capell-layout-builder::generic.page_copy_own_layout_on')
                    : __('capell-layout-builder::generic.page_copy_own_layout_off')))
                ->default(true)
                ->live()
                // Another layout was chosen on purpose, so the copy uses that one.
                ->visible($keepsItsLayout),
        ];
    }

    #[Override]
    public function copied(Page $original, Page $copy, array $data): void
    {
        if (($data[self::FIELD] ?? false) === true
            && self::isSame($copy->layout_id, $original->layout_id)
            && ! PageReviewGuard::stagesNewRecords()) {
            // Whoever may copy the page gets this one layout with it, without the right to add layouts elsewhere.
            GiveTheCopyItsOwnLayoutAndTextsAction::run($original, $copy);
        }

        CopyPicturesOfPageItemsAction::run($original, $copy);
    }

    private static function isSame(mixed $layoutId, mixed $other): bool
    {
        return is_numeric($layoutId) && is_numeric($other) && (int) $layoutId === (int) $other;
    }
}
