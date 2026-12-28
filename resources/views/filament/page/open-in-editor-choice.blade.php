{{-- A plain tick box: ticked is on, empty is off. It is no part of the page, so the form that saves drafts does not hear of it. --}}
<label class="layout-builder-choice">
    <input
        type="checkbox"
        {{ $action->getExtraAttributeBag()->class(['fi-checkbox-input fi-valid']) }}
        x-on:input.stop
        x-on:change.stop
        wire:click="{{ $action->getLivewireClickHandler() }}"
    />
    <span>{{ $action->getLabel() }}</span>
</label>
