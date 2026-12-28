@php
    $pictureUrl = $pictureUrl();
    $describesInSight = $descriptionIsInSight();
    $description = $descriptionSchema();
    $more = $moreSchema();
    $replaceName = $pictureName();
    $replaceName = trim(strip_tags($replaceName instanceof \Illuminate\Contracts\Support\Htmlable ? $replaceName->toHtml() : (string) $replaceName));
@endphp

{{-- A closing part tells its fields to open with "expand": a refused upload shows the upload box, a refused address the
     further settings. --}}
<div
    x-data="{ replacing: false }"
    data-layout-builder-surface="widget-picture"
    {{ $getExtraAttributeBag()->class(['layout-builder-widget-picture']) }}
>
    @if ($pictureUrl !== null)
        <div>
            {{-- The upload box has the same name on it once it is there. --}}
            <p
                class="layout-builder-widget-picture-name"
                x-show="! replacing"
            >
                {{ $pictureName() }}
            </p>

            <div class="layout-builder-widget-picture-shown">
                <img
                    src="{{ $pictureUrl }}"
                    alt=""
                    loading="lazy"
                    decoding="async"
                />

                {{-- A list can hold several pictures: a screen reader hears which one this replaces. --}}
                <button
                    type="button"
                    class="layout-builder-widget-picture-replace"
                    data-layout-builder-action="replace-picture"
                    aria-label="{{ __('capell-layout-builder::button.replace_picture') }}: {{ $replaceName }}"
                    aria-expanded="false"
                    x-bind:aria-expanded="replacing.toString()"
                    x-on:click="replacing = ! replacing"
                >
                    {{ __('capell-layout-builder::button.replace_picture') }}
                </button>
            </div>
        </div>
    @endif

    <div
        wire:key="{{ $getKey() }}-upload"
        x-on:expand="replacing = true"
        @if ($pictureUrl !== null)
            x-show="replacing"
            x-cloak
        @endif
    >
        {{ $uploadSchema() }}
    </div>

    @if ($describesInSight)
        {{ $description }}
    @endif

    @if (! $describesInSight || $more?->getComponents() !== [])
        @include('capell-layout-builder::filament.components.inspector-group-frame', [
            'name' => __('capell-layout-builder::generic.more_about_picture'),
            'value' => '',
            'fields' => [$describesInSight ? null : $description, $more],
            'attributes' => null,
        ])
    @endif
</div>
