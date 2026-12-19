<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab;

use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\BuildPageOutlineAction;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;

/**
 * The page's sections in the page form: a short, read-only list of the layout's
 * containers and their widgets, each opening the visual editor at that place.
 * The page editor shows a tab keyed with the Layout section prefix as a section
 * of its Layout tab. It shows to someone who may change the layout, once the
 * layout the page form shows is the saved one the editor opens.
 */
class OutlineTab
{
    public const string KEY = DefaultPageConfigurator::LAYOUT_SECTION_KEY_PREFIX . 'outline';

    public static function make(): Tab
    {
        return Tab::make(__('capell-layout-builder::tab.outline'))
            ->key(self::KEY, isInheritable: false)
            ->visible(fn (Get $get, ?Pageable $record = null): bool => self::page($get, $record) instanceof Page)
            ->schema([
                View::make('capell-layout-builder::filament.page.outline')
                    ->key('page-outline')
                    ->viewData(fn (Get $get, ?Pageable $record = null): array => [
                        'outline' => self::outline(self::page($get, $record)),
                    ]),
            ]);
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

    /**
     * @return list<array{label: string, url: string, widgets: list<array{label: string, url: string, missing: bool}>}>
     */
    private static function outline(?Page $page): array
    {
        $layout = $page instanceof Page ? VisualEditorPage::layoutFor($page) : null;

        if (! $page instanceof Page || ! $layout instanceof Layout) {
            return [];
        }

        $sections = [];

        foreach (BuildPageOutlineAction::run($layout, $page)->containers as $container) {
            $widgets = [];

            foreach ($container->widgets as $widget) {
                $widgets[] = [
                    'label' => $widget->label,
                    'url' => VisualEditorPage::urlFor($page, $container->key, $widget->widgetIndex),
                    'missing' => $widget->isMissing,
                ];
            }

            $sections[] = [
                'label' => $container->label,
                'url' => VisualEditorPage::urlFor($page, $container->key),
                'widgets' => $widgets,
            ];
        }

        return $sections;
    }
}
