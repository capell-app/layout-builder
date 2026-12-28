@php
    use Illuminate\Support\Js;

    $name = $action->getRowName();
    $row = (string) ($action->getArguments()['item'] ?? '');
@endphp

<x-filament::dropdown
    placement="bottom-end"
    class="layout-builder-inspector-row-menu"
    :data-inspector-row-menu="$row"
>
    <x-slot name="trigger">
        <x-filament::icon-button
            color="gray"
            icon="heroicon-m-ellipsis-vertical"
            :label="$name === '' ? $getLabel() : __('capell-layout-builder::button.more_for', ['name' => $name])"
            :tooltip="$getLabel()"
        />
    </x-slot>

    <x-filament::dropdown.list>
        @foreach ($action->getRowActions() as $rowAction)
            @if (in_array($rowAction->getName(), ['moveUp', 'moveDown'], true))
                <div x-on:click="keepFocusOnRow({{ Js::from($row) }})">
                    {{ $rowAction->grouped() }}
                </div>
            @else
                {{ $rowAction->grouped() }}
            @endif
        @endforeach
    </x-filament::dropdown.list>
</x-filament::dropdown>
