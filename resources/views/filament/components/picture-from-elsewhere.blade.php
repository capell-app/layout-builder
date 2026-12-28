@php
    $replace = __('capell-layout-builder::button.replace_picture');
@endphp

<div
    x-data
    data-layout-builder-surface="picture-from-elsewhere"
    class="layout-builder-widget-picture"
>
    <div class="layout-builder-widget-picture-shown">
        <img
            src="{{ $address }}"
            alt=""
            loading="lazy"
            decoding="async"
        />

        <button
            type="button"
            class="layout-builder-widget-picture-replace"
            data-layout-builder-action="replace-picture"
            aria-label="{{ $replace }}: {{ __('capell-layout-builder::generic.inspector_picture') }}"
            x-on:click="$wire.set('{{ $getContainer()->getStatePath() }}.meta.image_source_choosing', true)"
        >
            {{ $replace }}
        </button>
    </div>

    <p class="layout-builder-inspector-note">
        {{ __('capell-layout-builder::generic.inspector_picture_from_design_hint') }}
    </p>
</div>
