@php
    $addSiteAddressUrl = $this->addSiteAddressUrl();
@endphp

<div
    class="layout-builder-canvas-empty-state"
    data-layout-builder-surface="no-site-address"
>
    <p class="layout-builder-canvas-empty-description">
        @if ($addSiteAddressUrl !== null)
            {{ __('capell-layout-builder::message.site_has_no_address') }}
        @else
            {{ __('capell-layout-builder::message.site_has_no_address_ask') }}
        @endif
    </p>

    @if ($addSiteAddressUrl !== null)
        <x-filament::link :href="$addSiteAddressUrl">
            {{ __('capell-layout-builder::button.add_site_address') }}
        </x-filament::link>
    @endif
</div>
