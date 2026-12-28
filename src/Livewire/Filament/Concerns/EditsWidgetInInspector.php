<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorForm;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Capell\LayoutBuilder\Support\WidgetSwitches;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Attributes\Locked;

/**
 * The selected widget's fields, edited in the visual editor's right-hand panel. It is the same form and the same save
 * as the Edit widget slide-over. The panel stays open while the layout changes around it, so it remembers which widget
 * it opened and refuses to save once that place holds a different one.
 */
trait EditsWidgetInInspector
{
    /** @var array<array-key, mixed>|null */
    public ?array $inspectorWidgetData = null;

    #[Locked]
    public ?int $inspectorWidgetId = null;

    #[Locked]
    public ?string $inspectorContainerKey = null;

    #[Locked]
    public ?int $inspectorWidgetIndex = null;

    /** Goes up each time the stored settings are shown or saved, so the browser knows what counts as typed since. */
    #[Locked]
    public int $inspectorWidgetRevision = 0;

    /**
     * Whether selecting a widget should ask for its fields. Opening and saving check again for themselves.
     */
    public function showsInspectorFields(): bool
    {
        try {
            $this->assertCanUpdateLayout();
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }

    public function openInspectorWidget(string $containerKey, int $widgetIndex, string $clickedWords = ''): void
    {
        $showsFields = $this->showsInspectorFields();

        // Someone who may change words but not the layout still gets the words.
        if (! $showsFields && ! $this->showsInspectorWords()) {
            $this->assertCanUpdateLayout();
        }

        $this->ensureLoaded();
        $this->closeInspectorWidget();

        if (data_get($this->containers, [$containerKey, 'widgets', $widgetIndex]) === null || $this->isContainerWidgetMissing($containerKey, $widgetIndex)) {
            return;
        }

        $widget = $this->getContainerWidget($containerKey, $widgetIndex);

        // The canvas re-renders after a save and reselects from here.
        $this->selectWidget($containerKey, $widgetIndex);

        $this->inspectorWidgetId = $widget->id;
        $this->inspectorContainerKey = $containerKey;
        $this->inspectorWidgetIndex = $widgetIndex;

        // What cannot be saved is not offered: nobody types a change only to have it refused.
        if ($showsFields && WidgetForm::isKnownFor($widget) && SharedWidgetAccess::canChange(Filament::auth()->user(), $widget)) {
            $this->fillInspectorWidget($widget);
        }

        $this->openInspectorWords($clickedWords);
    }

    /** The open widget is also shown where this person may not change it, so its settings are not shown. */
    public function inspectorSettingsAreOutOfReach(): bool
    {
        return $this->inspectorWidgetId !== null && $this->inspectorWidgetData === null && $this->showsInspectorFields() && ! $this->inspectorKindIsGone();
    }

    /** Why the settings of the open widget are not shown. */
    public function inspectorSettingsOutOfReachReason(): string
    {
        $widget = $this->inspectorWidget();

        if (! $widget instanceof Widget || ! LayoutReviewGuard::widgetRequiresReview(Filament::auth()->user(), $widget)) {
            return (string) __('capell-layout-builder::message.inspector_settings_out_of_reach');
        }

        return $this->canEditLayout()
            ? (string) __('capell-layout-builder::message.inspector_settings_need_publish_right')
            : (string) __('capell-layout-builder::message.widget_needs_publish_right');
    }

    /** The package that gave the open widget its form is not installed any more. */
    public function inspectorKindIsGone(): bool
    {
        $widget = $this->inspectorWidget();

        return $widget instanceof Widget && $this->showsInspectorFields() && ! WidgetForm::isKnownFor($widget);
    }

    public function closeInspectorWidget(): void
    {
        $this->inspectorWidgetId = null;
        $this->inspectorContainerKey = null;
        $this->inspectorWidgetIndex = null;
        $this->inspectorWidgetData = null;
        $this->inspectorWidgetRevision++;
        $this->closeInspectorWords();
        $this->forgetDrawnInspectorValues();
        $this->resetValidation();
    }

    public function inspectorWidgetForm(Schema $schema): Schema
    {
        $widget = $this->inspectorWidget();
        $schema->statePath('inspectorWidgetData');

        if (! $widget instanceof Widget || ! WidgetForm::isKnownFor($widget)) {
            return $schema->components([]);
        }

        // A widget loaded with its siblings refuses to lazy load the relations the form reads.
        return InspectorForm::arrange(
            WidgetForm::configure($schema->operation('editOption')->record($widget->fresh() ?? $widget)),
        );
    }

    /**
     * The panel's one Save. The browser says which of its two forms were typed in. The words come first, and when they
     * are refused the settings are not saved either, as the message says.
     */
    public function saveInspector(bool $words, bool $settings): bool
    {
        return $this->keepInHistory(fn (): bool => $this->storeInspector($words, $settings));
    }

    public function saveInspectorWidget(): bool
    {
        return $this->keepInHistory(fn (): bool => $this->storeInspectorWidget());
    }

    /**
     * Saves a heading typed onto the canvas. The widget id is the one the card was drawn for, so a layout that
     * changed under the page cannot send the text to another widget.
     */
    public function saveCanvasWidgetHeading(string $containerKey, int $widgetIndex, int $widgetId, string $heading): bool
    {
        return $this->keepInHistory(fn (): bool => $this->storeCanvasWidgetHeading($containerKey, $widgetIndex, $widgetId, $heading));
    }

    /**
     * Takes a heading typed onto the canvas as if it was typed in the panel, so it is saved with everything else. False
     * when it was not taken; the words then stay where they were typed.
     */
    public function typeCanvasWidgetHeading(string $containerKey, int $widgetIndex, int $widgetId, string $heading): bool
    {
        $widget = $this->widgetForCanvasHeading($containerKey, $widgetIndex, $widgetId, $heading);

        if (! $widget instanceof Widget) {
            return false;
        }

        $this->assertCanChangeSharedWidget($widget);

        if ($this->inspectorWidget()?->id !== $widgetId) {
            $this->openInspectorWidget($containerKey, $widgetIndex);
            $this->rememberFilledPanel();
        }

        $translation = $widget->translation;
        $key = $translation instanceof Model ? $translation->getKey() : null;
        $field = 'translations.record-' . (is_scalar($key) ? (string) $key : '') . '.title';
        $data = $this->inspectorWidgetData ?? [];

        // Its form has no field for the heading, so there is nowhere to keep it until somebody saves.
        if (! Arr::has($data, $field)) {
            return $this->saveCanvasWidgetHeading($containerKey, $widgetIndex, $widgetId, $heading);
        }

        Arr::set($data, $field, trim(strip_tags($heading)));
        $this->inspectorWidgetData = $data;

        return true;
    }

    private function storeInspector(bool $words, bool $settings): bool
    {
        $widget = $settings ? $this->inspectorWidget() : null;

        // A refusal after the words were saved would say that nothing was.
        if ($widget instanceof Widget) {
            $this->assertCanUpdateLayout();
            $this->assertCanChangeSharedWidget($widget);
        }

        return (! $words || $this->saveInspectorWords()) && (! $settings || $this->saveInspectorWidget());
    }

    private function storeInspectorWidget(): bool
    {
        $this->assertCanUpdateLayout();

        $widget = $this->inspectorWidget();

        if (! $widget instanceof Widget) {
            $this->closeInspectorWidget();

            Notification::make()
                ->title(__('capell-layout-builder::message.inspector_widget_moved'))
                ->warning()
                ->send();

            return false;
        }

        // Its form is gone with its package, so what was typed would be dropped under a message that says it was saved.
        if ($this->inspectorKindIsGone()) {
            Notification::make()
                ->title(__('capell-layout-builder::message.inspector_kind_is_gone'))
                ->warning()
                ->persistent()
                ->send();

            return false;
        }

        $form = $this->inspectorWidgetForm;

        $record = $form->getRecord();
        $record = $record instanceof Widget ? $record : $widget;

        // Reading the state saves the form's relationships, so the checks come first.
        $this->assertCanChangeSharedWidget($record);

        $rawState = $form->getRawState();

        if (! $this->layoutBuilderActionFactory()->headlineAllowsSave($record, is_array($rawState) ? $rawState : [])) {
            return false;
        }

        if ($this->pageIsHeldBySomeoneElse) {
            $this->refuseInspectorWords((string) __('capell-layout-builder::message.inspector_words_page_locked'));

            return false;
        }

        if (! $this->layoutBuilderActionFactory()->saveWidgetForm($form, $record, $form->getState())) {
            return false;
        }

        // The canvas renders from the loaded widget, so it must not show the values from before the save.
        $widget->refresh();
        $this->inspectorWidgetRevision++;

        $this->tellPartWasSaved(Notification::make()
            ->title($this->savedText('capell-layout-builder::message.widget_updated'))
            ->success());

        return true;
    }

    private function storeCanvasWidgetHeading(string $containerKey, int $widgetIndex, int $widgetId, string $heading): bool
    {
        $widget = $this->widgetForCanvasHeading($containerKey, $widgetIndex, $widgetId, $heading);
        $heading = trim(strip_tags($heading));

        if (! $widget instanceof Widget) {
            return false;
        }

        if (! $this->layoutBuilderActionFactory()->saveWidgetHeading($widget, $heading)) {
            return false;
        }

        $widget->refresh();
        $this->markCanvasStale();

        // An open panel would otherwise save the old heading back over this one.
        if ($this->inspectorWidgetId === $widgetId) {
            $this->fillInspectorWidget($widget);
            $this->inspectorWidgetRevision++;
        }

        Notification::make()
            ->title($this->savedText('capell-layout-builder::message.widget_updated'))
            ->success()
            ->send();

        return true;
    }

    /** The widget a heading was typed on, when it is still there and the heading can be used. Otherwise it says why not. */
    private function widgetForCanvasHeading(string $containerKey, int $widgetIndex, int $widgetId, string $heading): ?Widget
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        $heading = trim(strip_tags($heading));

        if ($heading === '') {
            return null;
        }

        if (mb_strlen($heading) > 255) {
            Notification::make()
                ->title(__('capell-layout-builder::message.heading_too_long'))
                ->warning()
                ->send();

            return null;
        }

        $widget = data_get($this->containers, [$containerKey, 'widgets', $widgetIndex]) !== null && ! $this->isContainerWidgetMissing($containerKey, $widgetIndex)
            ? $this->getContainerWidget($containerKey, $widgetIndex)
            : null;

        if (! $widget instanceof Widget || $widget->id !== $widgetId) {
            Notification::make()
                ->title(__('capell-layout-builder::message.inspector_widget_moved'))
                ->warning()
                ->send();

            return null;
        }

        return $widget;
    }

    private function fillInspectorWidget(Widget $widget): void
    {
        $this->inspectorWidgetForm->fill(WidgetSwitches::formState($widget));
        $this->rememberFilledInspectorForm('inspectorWidgetForm');
    }

    private function inspectorWidget(): ?Widget
    {
        $containerKey = $this->inspectorContainerKey;
        $widgetIndex = $this->inspectorWidgetIndex;

        if ($containerKey === null || $widgetIndex === null || $this->inspectorWidgetId === null) {
            return null;
        }

        $this->ensureLoaded();

        if (data_get($this->containers, [$containerKey, 'widgets', $widgetIndex]) === null || $this->isContainerWidgetMissing($containerKey, $widgetIndex)) {
            return null;
        }

        $widget = $this->getContainerWidget($containerKey, $widgetIndex);

        return $widget->id === $this->inspectorWidgetId ? $widget : null;
    }
}
