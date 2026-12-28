<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Enums\PageOpeningChoice;
use Capell\Admin\Support\HeaderActions\ArrangeHeaderActions;
use Capell\Admin\Support\Pages\PageOpeningPreference;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\ResolvePublicPageUrlAction;
use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;

/**
 * The one action at the right of the full-screen editor's bar: a button and the menu behind its arrow, built like the page
 * form's. What saves stands first in the menu, and after a line everything that is not needed all the time.
 */
trait ArrangesTheBar
{
    /**
     * @param  bool  $hasCanvas  false in the page's list of words, where there is nothing to arrange
     * @return list<Action|ActionGroup>
     */
    public function barButtons(bool $hasCanvas = true): array
    {
        $saving = $this->waysToSave();
        $main = array_shift($saving);

        $menu = array_filter([
            $this->visibleInMenu($saving),
            $hasCanvas ? $this->visibleInMenu($this->toolsBehindTheArrow()) : [],
            $this->visibleInMenu($hasCanvas ? $this->waysAroundTheEditor() : [$this->viewPageAction, $this->openPagesInFormAction]),
        ]);

        return array_values(array_filter([
            $main,
            $menu === [] ? null : ActionGroup::make(array_map(
                static fn (array $items): ActionGroup => ActionGroup::make($items)->dropdown(false),
                array_values($menu),
            ))
                ->label(__('capell-layout-builder::button.toolbar_more'))
                ->tooltip(__('capell-layout-builder::button.toolbar_more'))
                ->icon('heroicon-m-chevron-down')
                ->button()
                ->hiddenLabel()
                ->color('primary')
                ->dropdownPlacement('bottom-end')
                ->dropdownWidth(Width::Small)
                ->dropdownMaxHeight(ArrangeHeaderActions::MENU_MAX_HEIGHT)
                ->extraAttributes(['data-publish-menu' => true, 'data-layout-builder-action' => 'menu']),
        ]));
    }

    public function toggleStructureAction(): Action
    {
        return Action::make('toggleStructure')
            ->label(__('capell-layout-builder::button.structure'))
            ->icon('heroicon-o-bars-3-bottom-left')
            ->alpineClickHandler('compactPanels ? openTree(toolbarButton()) : toggleTreeCollapsed()')
            // It asks the server for nothing, so no request under way switches it off.
            ->livewireTarget('toggleStructure')
            ->extraAttributes([
                'data-layout-builder-action' => 'toggle-structure',
                'aria-keyshortcuts' => '/',
                'title' => __('capell-layout-builder::heading.layout_structure') . ' - /',
                'role' => 'menuitemcheckbox',
                'x-bind:aria-checked' => "(compactPanels ? treeOpen : ! treeCollapsed) ? 'true' : 'false'",
            ]);
    }

    /** Seldom used, so it stands in the menu. It changes how the editor draws the widgets and never what visitors see. */
    public function showAsRowsAction(): Action
    {
        return Action::make('showAsRows')
            ->label(__('capell-layout-builder::button.show_as_rows'))
            ->icon('heroicon-o-bars-4')
            ->alpineClickHandler('toggleCanvasView()')
            ->livewireTarget('showAsRows')
            ->extraAttributes([
                'data-layout-builder-action' => 'show-as-rows',
                'title' => __('capell-layout-builder::button.show_as_rows_tooltip'),
                'role' => 'menuitemcheckbox',
                'x-bind:aria-checked' => "canvasView === 'rows' ? 'true' : 'false'",
            ]);
    }

    public function viewPageAction(): Action
    {
        $address = $this->page instanceof Page ? ResolvePublicPageUrlAction::run($this->page) : null;

        return Action::make('viewPage')
            ->label(__('capell-admin::button.view_page'))
            ->icon('heroicon-m-arrow-top-right-on-square')
            ->visible($address !== null)
            ->url($address, shouldOpenInNewTab: true)
            ->extraAttributes(['data-layout-builder-action' => 'view-page']);
    }

    public function viewPagesUsingLayoutAction(): Action
    {
        return Action::make('viewPagesUsingLayout')
            ->label(__('capell-layout-builder::button.view_pages_using_layout'))
            ->icon('heroicon-o-queue-list')
            ->visible(fn (): bool => $this->layoutIsSharedWithOtherPages)
            ->url(fn (): string => $this->getPagesUsingLayoutUrl())
            ->extraAttributes(['data-layout-builder-action' => 'view-pages']);
    }

    /** This person's own choice for every page. Taken back, each page opens where its words are. */
    public function openPagesInFormAction(): Action
    {
        // Asked when it is drawn: the press changes the answer, and the item is made before it.
        $isChosen = static fn (): bool => resolve(PageOpeningPreference::class)->of(Filament::auth()->user()) === PageOpeningChoice::Form;

        return Action::make('openPagesInForm')
            ->label(__('capell-layout-builder::button.open_pages_in_form'))
            ->icon(static fn (): string => $isChosen() ? 'heroicon-m-check' : 'heroicon-o-document-text')
            ->extraAttributes(static fn (): array => [
                'data-layout-builder-action' => 'open-pages-in-form',
                // It changes nothing on this page, so it stays usable while somebody else holds it.
                'data-capell-content-lock-exempt' => true,
                'role' => 'menuitemcheckbox',
                'aria-checked' => $isChosen() ? 'true' : 'false',
            ])
            ->action(static function (): void {
                $choice = resolve(PageOpeningPreference::class)->toggle(Filament::auth()->user(), PageOpeningChoice::Form);

                Notification::make('page-opening-choice')
                    ->title($choice === PageOpeningChoice::Form
                        ? __('capell-layout-builder::message.pages_open_in_form')
                        : __('capell-layout-builder::message.pages_open_as_before'))
                    ->success()
                    ->send();
            });
    }

    /** @return list<Action> the main button first, then what its arrow offers */
    private function waysToSave(): array
    {
        if (! $this->savesInPageDraft && $this->page instanceof Page) {
            // A copy that an extension keeps is saved in place, and goes to review from the page form.
            return array_values(array_map(
                static fn (Action $action): Action => $action->extraAttributes(['x-init' => 'followPageLock($el)'], merge: true),
                array_filter(
                    [$this->saveLayoutAction, $this->sendPageForReviewAction],
                    static fn (Action $action): bool => $action->isVisible(),
                ),
            ));
        }

        $saving = $this->pageSaving;

        return $saving?->main === null ? [] : [$this->buttonFor($saving->main), ...array_map($this->buttonFor(...), $saving->menu)];
    }

    /**
     * What is needed now and then: Redo, and the page as a computer, a tablet or a phone shows it. Undo stands in the bar,
     * and here only on a phone, whose bar has no room for it.
     *
     * @return list<Action>
     */
    private function toolsBehindTheArrow(): array
    {
        return [
            $this->historyStep('undo', 'heroicon-o-arrow-uturn-left', $this->layoutUndoSnapshots !== [])
                ->extraAttributes(['class' => 'layout-builder-phone-only'], merge: true),
            $this->historyStep('redo', 'heroicon-o-arrow-uturn-right', $this->layoutRedoSnapshots !== []),
            ...array_map(static fn (LayoutBreakpoint $breakpoint): Action => Action::make('previewAs' . ucfirst($breakpoint->value))
                ->label(__('capell-layout-builder::button.preview_as_' . $breakpoint->value))
                ->icon(match ($breakpoint) {
                    LayoutBreakpoint::Desktop => 'heroicon-o-computer-desktop',
                    LayoutBreakpoint::Tablet => 'heroicon-o-device-tablet',
                    LayoutBreakpoint::Mobile => 'heroicon-o-device-phone-mobile',
                })
                ->alpineClickHandler("setActiveBreakpointPreview('{$breakpoint->value}')")
                ->livewireTarget('previewAs')
                ->extraAttributes([
                    'data-layout-builder-action' => 'preview-' . $breakpoint->value,
                    'role' => 'menuitemradio',
                    'x-bind:aria-checked' => "activeBreakpoint === '{$breakpoint->value}' ? 'true' : 'false'",
                ]), LayoutBreakpoint::cases()),
        ];
    }

    private function historyStep(string $step, string $icon, bool $isPossible): Action
    {
        return Action::make($step . 'FromTheMenu')
            ->label(__('capell-layout-builder::button.' . $step))
            ->icon($icon)
            ->visible($isPossible)
            // The same question as the button in the bar asks, when words typed in the panel would be lost.
            ->alpineClickHandler("confirmLosingInspectorText() && editorWire().\$call('{$step}LayoutMutation')")
            ->extraAttributes([
                'data-layout-builder-action' => 'menu-' . $step,
                'x-init' => 'followPageLock($el)',
            ]);
    }

    /** @return list<Action> */
    private function waysAroundTheEditor(): array
    {
        return [
            $this->toggleStructureAction,
            $this->showAsRowsAction,
            // The bar stands outside the part that Admin's page lock makes read-only, so what changes something follows it here.
            $this->themeSettingsAction->extraAttributes([
                'x-init' => 'followPageLock($el)',
                'x-on:click.capture' => 'askBeforeThemeRail($event)',
            ], merge: true),
            $this->switchPageAction->extraAttributes([
                // Leaving for another page changes nothing, so it stays usable while somebody else holds this one.
                'data-capell-content-lock-exempt' => true,
                'data-layout-builder-action' => 'switch-page',
            ], merge: true),
            $this->viewPageAction,
            $this->viewPagesUsingLayoutAction,
            ...($this->saysLayoutNeedsPublishRight() || ! $this->layoutIsSharedWithOtherPages ? [] : [
                $this->useLayoutOnThisPageOnlyAction->icon('heroicon-o-document')->extraAttributes([
                    'x-init' => 'followPageLock($el)',
                    'data-layout-builder-action' => 'use-on-this-page-only',
                ], merge: true),
            ]),
            $this->openPagesInFormAction,
        ];
    }

    /**
     * @param  list<Action>  $actions
     * @return list<Action>
     */
    private function visibleInMenu(array $actions): array
    {
        return array_values(array_map(
            static fn (Action $action): Action => $action->grouped()->color('gray'),
            array_filter($actions, static fn (Action $action): bool => $action->isVisible()),
        ));
    }
}
