<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab;

use Capell\Admin\Enums\PageOpeningChoice;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Support\Pages\PageOpeningPreference;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\BuildPageOutlineAction;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;

/**
 * What the page is made of, in the page form: one tab for each area of its layout,
 * holding a read-only list of the area's items. Each item opens the visual editor
 * at its place, and one button beside the tabs opens the editor itself. Below it stands
 * each person's own choice to open every page there.
 * The page editor shows a tab keyed with the Layout section prefix as a section
 * of its Layout tab. It has no heading: the tabs carry the name for screen readers.
 * It shows to someone who may change the layout, once the layout the page form
 * shows is the saved one the editor opens. On a copy that waits in a workspace, which the
 * editor does not open, one line says how to change the widgets instead.
 */
class OutlineTab
{
    public const string KEY = DefaultPageConfigurator::LAYOUT_SECTION_KEY_PREFIX . 'outline';

    public static function make(): Tab
    {
        return Tab::make()
            ->key(self::KEY, isInheritable: false)
            ->visible(static fn (Get $get, ?Pageable $record = null): bool => self::page($get, $record) instanceof Page || VisualEditorPage::waitsForEditor($record))
            ->schema([
                Text::make(__('capell-layout-builder::message.page_waits_in_workspace'))
                    ->extraAttributes(['data-layout-builder-surface' => 'page-waits-in-workspace'])
                    ->visible(static fn (?Pageable $record = null): bool => VisualEditorPage::waitsForEditor($record)),
                Flex::make([
                    Tabs::make(__('capell-layout-builder::tab.page_items'))
                        ->key('page-items')
                        ->contained(false)
                        ->extraAttributes(['class' => 'layout-builder-outline', 'data-layout-builder-surface' => 'page-outline'])
                        ->visible(static fn (Get $get, ?Pageable $record = null): bool => self::hasAreas(self::page($get, $record)))
                        ->tabs(static fn (Get $get, ?Pageable $record = null): array => self::areas(self::page($get, $record)))
                        ->activeTab(self::firstAreaWithItems(...)),
                    Text::make(__('capell-layout-builder::message.page_outline_empty'))
                        ->extraAttributes(['data-layout-builder-surface' => 'page-outline-empty'])
                        ->visible(static fn (Get $get, ?Pageable $record = null): bool => ! self::hasAreas(self::page($get, $record))),
                    Actions::make([
                        // A button, not one more tab: the editor takes the whole window.
                        Action::make('openPageVisualEditor')
                            ->label(__('capell-layout-builder::button.change_in_visual_editor'))
                            ->icon(Heroicon::OutlinedPaintBrush)
                            ->color('gray')
                            ->url(static fn (?Pageable $record = null): ?string => $record instanceof Page
                                ? VisualEditorPage::urlFor($record)
                                : null)
                            ->extraAttributes(['class' => 'layout-builder-outline-button', 'data-layout-builder-action' => 'change-in-visual-editor']),
                    ])->key('page-outline-actions')->grow(false),
                ])
                    // On a phone the tabs take the full width and the button sits below them.
                    ->from('md')
                    ->visible(static fn (Get $get, ?Pageable $record = null): bool => self::page($get, $record) instanceof Page)
                    ->columnSpanFull(),
                Actions::make([self::opensPagesHereAction()])
                    ->key('page-opening-choice')
                    ->alignEnd()
                    ->visible(static fn (Get $get, ?Pageable $record = null): bool => self::page($get, $record) instanceof Page)
                    ->columnSpanFull(),
            ]);
    }

    /** A tick box for this person alone. Unticked, each page opens where its words are. */
    private static function opensPagesHereAction(): Action
    {
        $isChosen = static fn (): bool => resolve(PageOpeningPreference::class)->of(Filament::auth()->user()) === PageOpeningChoice::Editor;

        return Action::make('openPagesInVisualEditor')
            ->label(__('capell-layout-builder::button.open_pages_in_visual_editor'))
            ->view('capell-layout-builder::filament.page.open-in-editor-choice')
            ->extraAttributes(static fn (): array => ['checked' => $isChosen(), 'data-layout-builder-action' => 'open-pages-in-visual-editor'])
            ->action(static function (): void {
                $choice = resolve(PageOpeningPreference::class)->toggle(Filament::auth()->user(), PageOpeningChoice::Editor);

                Notification::make('page-opening-choice')
                    ->title($choice === PageOpeningChoice::Editor
                        ? __('capell-layout-builder::message.pages_open_in_visual_editor')
                        : __('capell-layout-builder::message.pages_open_as_before'))
                    ->success()
                    ->send();
            });
    }

    /**
     * The page, when its form shows the saved layout and the visual editor is offered for it.
     */
    private static function page(Get $get, ?Pageable $record): ?Page
    {
        if (! $record instanceof Page || ! LayoutTab::chosenLayoutIsSaved($get('layout_id'), $record->getAttribute('layout_id'))) {
            return null;
        }

        return VisualEditorPage::offersEditorFor($record) ? $record : null;
    }

    private static function hasAreas(?Page $page): bool
    {
        $areas = $page instanceof Page ? VisualEditorPage::layoutFor($page)?->getAttribute('containers') : null;

        return is_array($areas) && $areas !== [];
    }

    /**
     * The layout's areas in its own order, each with the number of its items.
     *
     * @return list<Tab>
     */
    private static function areas(?Page $page): array
    {
        $layout = $page instanceof Page ? VisualEditorPage::layoutFor($page) : null;

        if (! $page instanceof Page || ! $layout instanceof Layout) {
            return [];
        }

        $areas = [];

        foreach (BuildPageOutlineAction::run($layout, $page)->containers as $container) {
            $items = [];

            foreach ($container->widgets as $widget) {
                $items[] = [
                    'label' => $widget->label,
                    'url' => VisualEditorPage::urlFor($page, $container->key, $widget->widgetIndex),
                    'missing' => $widget->isMissing,
                ];
            }

            $areas[] = Tab::make($container->label)
                // Two areas can share a name, and another layout's areas are other tabs.
                ->key('area-' . LayoutTab::layoutKey($layout) . '-' . count($areas), isInheritable: false)
                ->badge(count($items))
                ->schema([
                    View::make('capell-layout-builder::filament.page.outline')->viewData(['items' => $items]),
                ]);
        }

        return $areas;
    }

    private static function firstAreaWithItems(Tabs $component): int
    {
        $areas = array_values(array_filter(
            $component->getChildSchema()?->getComponents() ?? [],
            static fn (mixed $area): bool => $area instanceof Tab,
        ));

        $first = array_find_key($areas, static fn (Tab $area): bool => (int) $area->getBadge() > 0);

        return ($first ?? 0) + 1;
    }
}
