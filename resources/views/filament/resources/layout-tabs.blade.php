@php
    use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\LayoutPresetResource;
    use Capell\LayoutBuilder\Filament\Resources\Layouts\Pages\ListLayouts;

    $layoutsUrl = ListLayouts::getResource()::getUrl('index');
@endphp

@if (LayoutPresetResource::canViewAny())
    <x-filament::tabs
        :label="__('capell-layout-builder::navigation.layouts_tabs')"
    >
        <x-filament::tabs.item
            tag="a"
            :href="$layoutsUrl"
            :active="! $presetsActive"
        >
            {{ __('capell-layout-builder::navigation.layouts') }}
        </x-filament::tabs.item>

        <x-filament::tabs.item
            tag="a"
            :href="LayoutPresetResource::getUrl('index')"
            :active="$presetsActive"
        >
            {{ __('capell-layout-builder::navigation.layout_presets') }}
        </x-filament::tabs.item>
    </x-filament::tabs>
@endif
