{{-- The selected widget's fields, for the visual editor's right-hand inspector. --}}
@if ($this->inspectorWidgetId !== null)
    <form
        class="layout-builder-inspector-card layout-builder-inspector-fields"
        wire:key="layout-builder-inspector-fields-{{ $this->inspectorWidgetId }}"
        wire:submit="saveInspectorWidget"
        novalidate
        data-layout-builder-surface="inspector-fields"
    >
        {{ $this->inspectorWidgetForm }}

        <p class="layout-builder-inspector-note">
            {{ __('capell-layout-builder::message.edit_widget_linked') }}
        </p>

        <div>
            <x-filament::button
                type="submit"
                size="sm"
                wire:loading.attr="disabled"
                wire:target="saveInspectorWidget"
            >
                {{ __('capell-layout-builder::button.save_changes') }}
            </x-filament::button>
        </div>
    </form>
@endif
