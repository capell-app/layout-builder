<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab;

use Capell\Admin\Actions\ReplicateLayoutAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Enums\LivewireComponentsEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

/**
 * The page editor's Layout tab: one line naming the layout and how many other
 * pages share it, with links to edit it or clone it for this page. Edit widgets
 * opens this page's widgets in the layout builder below the line.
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
                        // Page editors without layout rights still edit this page's widgets here,
                        // with the page attached so page-specific widget overrides stay reachable.
                        Action::make('editPageWidgets')
                            ->label(__('capell-layout-builder::button.edit_page_widgets'))
                            ->link()
                            ->visible(fn (Get $get): bool => ! $get('layout_builder_open'))
                            ->action(fn (Set $set): mixed => $set('layout_builder_open', true)),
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
                            // While the builder is open it stays on this layout, so cloning then would
                            // send the edits meant for the copy to the shared layout.
                            ->visible(fn (Get $get, ?Pageable $record = null): bool => ! $get('layout_builder_open')
                                && ($layout = self::layout($get, $record)) instanceof Layout
                                && self::otherPagesCount($layout, $record) > 0
                                && self::can('update', $layout)
                                && self::can('create', Layout::class))
                            ->action(function (Get $get, Set $set, ?Pageable $record = null): void {
                                $layout = self::layout($get, $record);

                                abort_unless($layout instanceof Layout && self::can('update', $layout) && self::can('create', Layout::class), 403);

                                $copy = ReplicateLayoutAction::run($layout);
                                $set('layout_id', $copy->getKey());

                                Notification::make('layout-cloned-for-page')
                                    ->body(__('capell-layout-builder::message.layout_cloned_for_page'))
                                    ->success()
                                    ->send();
                            }),
                    ])->key('page-layout-actions')->grow(false),
                ])->verticallyAlignCenter(),
                Hidden::make('layout_builder_open')->default(false)->dehydrated(false),
                Group::make([
                    Livewire::make(
                        LivewireComponentsEnum::LayoutBuilder->value,
                        fn (Get $get, ?Pageable $record = null): array => ($layout = self::layout($get, $record)) instanceof Layout && $record instanceof Pageable
                            ? [
                                'record' => null,
                                'siteId' => $record->site_id,
                                'layoutId' => $layout->getKey(),
                                'pageId' => $record->getKey(),
                                'pageClass' => $record::class,
                                'lazy' => config('capell-layout-builder.layout_builder.lazy', true) ? 'on-load' : false,
                            ]
                            : [],
                    )->columnSpanFull(),
                ])->visible(fn (Get $get): bool => (bool) $get('layout_builder_open')),
            ]);
    }

    private static function layout(Get $get, ?Pageable $record): ?Layout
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
