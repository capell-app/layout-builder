<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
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

    public function openInspectorWidget(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();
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

        $this->inspectorWidgetForm->fill($widget->attributesToArray());
    }

    public function closeInspectorWidget(): void
    {
        $this->inspectorWidgetId = null;
        $this->inspectorContainerKey = null;
        $this->inspectorWidgetIndex = null;
        $this->inspectorWidgetData = null;
        $this->resetValidation();
    }

    public function inspectorWidgetForm(Schema $schema): Schema
    {
        $widget = $this->inspectorWidget();
        $schema->statePath('inspectorWidgetData');

        if (! $widget instanceof Widget) {
            return $schema->components([]);
        }

        // A widget loaded with its siblings refuses to lazy load the relations the form reads.
        return WidgetForm::configure($schema->operation('editOption')->record($widget->fresh() ?? $widget));
    }

    public function saveInspectorWidget(): void
    {
        $this->assertCanUpdateLayout();

        $widget = $this->inspectorWidget();

        if (! $widget instanceof Widget) {
            $this->closeInspectorWidget();

            Notification::make()
                ->title(__('capell-layout-builder::message.inspector_widget_moved'))
                ->warning()
                ->send();

            return;
        }

        $form = $this->inspectorWidgetForm;

        $record = $form->getRecord();
        $record = $record instanceof Widget ? $record : $widget;

        // Reading the state saves the form's relationships, so the check comes first.
        $this->assertCanChangeSharedWidget($record);

        $rawState = $form->getRawState();

        if (! $this->layoutBuilderActionFactory()->headlineAllowsSave($record, is_array($rawState) ? $rawState : [])) {
            return;
        }

        if (! $this->layoutBuilderActionFactory()->saveWidgetForm($form, $record, $form->getState())) {
            return;
        }

        // The canvas renders from the loaded widget, so it must not show the values from before the save.
        $widget->refresh();

        Notification::make()
            ->title(__('capell-layout-builder::message.widget_updated'))
            ->success()
            ->send();
    }

    /**
     * Saves a heading typed onto the canvas. The widget id is the one the card was drawn for, so a layout that
     * changed under the page cannot send the text to another widget.
     */
    public function saveCanvasWidgetHeading(string $containerKey, int $widgetIndex, int $widgetId, string $heading): bool
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        $heading = trim(strip_tags($heading));

        if ($heading === '' || mb_strlen($heading) > 255) {
            return false;
        }

        $widget = data_get($this->containers, [$containerKey, 'widgets', $widgetIndex]) !== null && ! $this->isContainerWidgetMissing($containerKey, $widgetIndex)
            ? $this->getContainerWidget($containerKey, $widgetIndex)
            : null;

        if (! $widget instanceof Widget || $widget->id !== $widgetId) {
            Notification::make()
                ->title(__('capell-layout-builder::message.inspector_widget_moved'))
                ->warning()
                ->send();

            return false;
        }

        if (! $this->layoutBuilderActionFactory()->saveWidgetHeading($widget, $heading)) {
            return false;
        }

        $widget->refresh();
        $this->markCanvasStale();

        // An open panel would otherwise save the old heading back over this one.
        if ($this->inspectorWidgetId === $widgetId) {
            $this->inspectorWidgetForm->fill($widget->attributesToArray());
        }

        Notification::make()
            ->title(__('capell-layout-builder::message.widget_updated'))
            ->success()
            ->send();

        return true;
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
