<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Enums\LivewireComponentsEnum;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The page's widgets in the layout builder, to reorder or remove. The page editor
 * shows a tab keyed with the Layout section prefix as the Arrange section of its
 * Layout tab, so the tab row stays short. The builder stays mounted, so the page
 * save still saves its widget changes.
 */
class ArrangeTab
{
    /**
     * DefaultPageConfigurator::LAYOUT_SECTION_KEY_PREFIX in Core, plus this section's name. Kept as
     * a literal so an older Core still loads; a test checks it against Core's prefix.
     */
    public const string KEY = 'layout-section-arrange';

    public static function make(): Tab
    {
        return Tab::make(__('capell-layout-builder::tab.arrange'))
            ->key(self::KEY, isInheritable: false)
            ->visible(fn (Get $get, ?Pageable $record = null): bool => $record instanceof Pageable && LayoutTab::layout($get, $record) instanceof Layout)
            ->schema([
                Livewire::make(
                    LivewireComponentsEnum::LayoutBuilder->value,
                    fn (Get $get, ?Pageable $record = null): array => ($layout = LayoutTab::layout($get, $record)) instanceof Layout && $record instanceof Pageable
                        ? [
                            'record' => null,
                            'siteId' => $record->site_id,
                            'layoutId' => $layout->getKey(),
                            'pageId' => $record->getKey(),
                            'pageClass' => $record::class,
                            'savedByPageForm' => self::pageSaveSavesLayout(),
                            'lazy' => config('capell-layout-builder.layout_builder.lazy', true) ? 'on-load' : false,
                        ]
                        : [],
                )
                    // A new layout, such as a clone, mounts a new builder on it.
                    ->key(fn (Get $get, ?Pageable $record = null): string => 'page-layout-builder-' . LayoutTab::layoutKey(LayoutTab::layout($get, $record)))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The page Save dispatches save-layout to the builder. A page draft handler (publishing
     * studio's Save draft) saves through its own path and never does, so the builder keeps
     * its own Save layout button there.
     */
    public static function pageSaveSavesLayout(): bool
    {
        return ! app()->bound('capell.workspace.page-draft-handler');
    }
}
