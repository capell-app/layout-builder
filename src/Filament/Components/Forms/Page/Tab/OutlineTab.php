<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab;

use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Enums\LivewireComponentsEnum;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The visual editor in the page form: the page as visitors see it, with its widgets to choose and change. It saves in the
 * page's draft, and the form's one Save puts words and layout live together.
 * The page editor shows a tab keyed with the Layout section prefix as a section of its Layout tab. It shows to someone who
 * may change the layout, once the layout the page form shows is the saved one the editor opens. On a copy that waits in a
 * workspace, which the editor does not open, one line says how to change the widgets instead.
 */
class OutlineTab
{
    public const string KEY = DefaultPageConfigurator::LAYOUT_SECTION_KEY_PREFIX . 'outline';

    public static function make(): Tab
    {
        return Tab::make()
            ->key(self::KEY, isInheritable: false)
            ->visible(static fn (?Pageable $record = null): bool => self::page($record) instanceof Page || VisualEditorPage::waitsForEditor($record))
            ->schema([
                Text::make(__('capell-layout-builder::message.page_waits_in_workspace'))
                    ->extraAttributes(['data-layout-builder-surface' => 'page-waits-in-workspace'])
                    ->visible(static fn (?Pageable $record = null): bool => VisualEditorPage::waitsForEditor($record)),
                Text::make(static fn (?Pageable $record = null): string => $record instanceof Page && $record->publishVisibilityState() === PublishVisibilityStateEnum::published
                    ? __('capell-layout-builder::message.save_before_editing_other_layout_live')
                    : __('capell-layout-builder::message.save_before_editing_other_layout'))
                    ->visible(static fn (Get $get, ?Pageable $record = null): bool => self::page($record) instanceof Page && self::anotherLayoutIsChosen($get, $record)),
                // Hidden, not gone, while another layout is chosen: what somebody typed in it is still there when they go back.
                Group::make([Livewire::make(
                    LivewireComponentsEnum::LayoutBuilder->value,
                    static fn (Page $record): array => [
                        'siteId' => $record->site_id,
                        'layoutId' => $record->layout_id,
                        'pageId' => $record->getKey(),
                        'pageClass' => $record::class,
                        'inPageForm' => true,
                    ],
                )
                    // Another layout is another editor. It loads when the tab is opened.
                    ->key(static fn (?Pageable $record = null): string => 'page-visual-editor-' . self::page($record)?->layout_id)
                    ->lazy()
                    ->columnSpanFull()])
                    ->visible(static fn (?Pageable $record = null): bool => self::page($record) instanceof Page)
                    ->extraAttributes(static fn (Get $get, ?Pageable $record = null): array => self::anotherLayoutIsChosen($get, $record) ? ['class' => 'hidden'] : [])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The page, when the visual editor is offered for it.
     */
    private static function page(?Pageable $record): ?Page
    {
        return $record instanceof Page && VisualEditorPage::offersEditorFor($record) ? $record : null;
    }

    private static function anotherLayoutIsChosen(Get $get, ?Pageable $record): bool
    {
        return $record instanceof Page && ! LayoutTab::chosenLayoutIsSaved($get('layout_id'), $record->getAttribute('layout_id'));
    }
}
