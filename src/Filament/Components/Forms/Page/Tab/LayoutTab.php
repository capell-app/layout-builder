<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab;

use Capell\Admin\Actions\ReplicateLayoutAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

/**
 * The page editor's Layout tab: one line naming the layout and how many other
 * pages share it, with links to open the visual editor, edit the layout or clone
 * it for this page. The Outline section below it lists the layout's sections and
 * widgets (see OutlineTab); they are arranged in the visual editor.
 */
class LayoutTab
{
    public static function make(): Tab
    {
        return Tab::make(__('capell-admin::tab.layout'))
            ->icon(Heroicon::OutlinedViewColumns)
            ->visible(fn (Get $get, ?Pageable $record = null): bool => $record instanceof Pageable && self::layout($get, $record) instanceof Layout)
            ->schema([
                Flex::make([
                    Text::make(function (Get $get, ?Pageable $record = null): string {
                        $layout = self::layout($get, $record);

                        if (! $layout instanceof Layout) {
                            return '';
                        }

                        return trans_choice('capell-layout-builder::message.page_layout_summary', self::otherPagesCount($layout, $record), [
                            'layout' => $layout->name,
                        ]);
                    }),
                    Actions::make([
                        Action::make('openPageVisualEditor')
                            ->label(__('capell-layout-builder::button.visual_editor'))
                            ->link()
                            ->url(fn (?Pageable $record = null): ?string => $record instanceof Page
                                ? VisualEditorPage::urlFor($record)
                                : null)
                            // The saved layout opens there, so the link waits until a newly chosen one is saved.
                            ->visible(fn (Get $get, ?Pageable $record = null): bool => $record instanceof Page
                                && self::chosenLayoutIsSaved($get('layout_id'), $record->getAttribute('layout_id'))
                                && VisualEditorPage::offersEditorFor($record)),
                        Action::make('editPageLayout')
                            ->label(__('capell-layout-builder::button.edit_layout'))
                            ->link()
                            ->url(fn (Get $get, ?Pageable $record = null): ?string => ($layout = self::layout($get, $record)) instanceof Layout
                                ? AdminSurfaceLookup::resource(ResourceEnum::Layout)::getUrl('edit', ['record' => $layout])
                                : null)
                            ->visible(fn (Get $get, ?Pageable $record = null): bool => self::can('update', self::layout($get, $record))),
                        Action::make('clonePageLayout')
                            ->label(__('capell-layout-builder::button.clone'))
                            ->tooltip(__('capell-layout-builder::button.clone_layout_for_page'))
                            ->link()
                            ->requiresConfirmation()
                            ->modalDescription(__('capell-layout-builder::message.clone_layout_for_page_confirmation'))
                            ->visible(fn (Get $get, ?Pageable $record = null): bool => ($layout = self::layout($get, $record)) instanceof Layout
                                && self::otherPagesCount($layout, $record) > 0
                                && self::can('update', $layout)
                                && self::can('create', Layout::class))
                            ->action(function (Get $get, Set $set, ?Pageable $record = null): void {
                                $layout = self::layout($get, $record);

                                abort_unless($layout instanceof Layout && self::can('update', $layout) && self::can('create', Layout::class), 403);

                                $copy = ReplicateLayoutAction::run($layout);
                                // The builder is keyed by layout, so it mounts again on the copy.
                                $set('layout_id', $copy->getKey());

                                Notification::make('layout-cloned-for-page')
                                    ->body(__('capell-layout-builder::message.layout_cloned_for_page'))
                                    ->success()
                                    ->send();
                            }),
                    ])->key('page-layout-actions')->grow(false),
                ])
                    // On a phone the summary takes the full width and the links sit below it.
                    ->from('md')
                    ->verticallyAlignCenter(),
            ]);
    }

    public static function layoutKey(?Layout $layout): string
    {
        $key = $layout?->getKey();

        return is_int($key) || is_string($key) ? (string) $key : 'none';
    }

    public static function layout(Get $get, ?Pageable $record): ?Layout
    {
        if (! $record instanceof Pageable) {
            return null;
        }

        $layoutId = $get('layout_id') ?? $record->getAttribute('layout_id');

        if (! is_numeric($layoutId)) {
            return null;
        }

        // The page's own layout is already loaded; only a newly chosen one needs a query.
        $current = $record->getRelationValue('layout');

        if ($current instanceof Layout && is_numeric($currentId = $current->getKey()) && (int) $currentId === (int) $layoutId) {
            return $current;
        }

        /** @var class-string<Layout> $model */
        $model = Layout::class;

        // Only a layout this page's site may use: a site's own, or a shared one.
        return $model::query()
            ->where(fn ($query) => $query->whereNull('site_id')->orWhere('site_id', $record->site_id))
            ->whereKey((int) $layoutId)
            ->first();
    }

    public static function chosenLayoutIsSaved(mixed $chosen, mixed $saved): bool
    {
        return is_numeric($chosen) && is_numeric($saved) && (int) $chosen === (int) $saved;
    }

    private static function otherPagesCount(Layout $layout, ?Pageable $record): int
    {
        $query = $layout->pages();

        // The count covers pages; an article is not in that table, so only a page is left out of it.
        if ($record instanceof Pageable && $record instanceof ($query->getModel())) {
            $query->whereKeyNot($record->getKey());
        }

        return $query->count();
    }

    private static function can(string $ability, mixed $subject): bool
    {
        return $subject !== null && (bool) Filament::auth()->user()?->can($ability, $subject);
    }
}
