{{-- The picture of a section, or nothing at all, so that a section without one has no gap. --}}
@props(['image' => null, 'url' => null, 'sizes' => '(min-width: 48rem) 48rem, 100vw'])

@if (is_array($image) && filled($image['url'] ?? null))
    <x-capell-block-library::picture-link :url="$url">
        <img
            src="{{ $image['url'] }}"
            @if (filled($image['srcset'] ?? null))
                srcset="{{ $image['srcset'] }}"
                sizes="{{ $sizes }}"
            @endif
            alt="{{ $image['alt'] ?? '' }}"
            @if (is_int($image['width'] ?? null) && is_int($image['height'] ?? null))
                width="{{ $image['width'] }}"
                height="{{ $image['height'] }}"
            @endif
            loading="lazy"
            decoding="async"
            {{ $attributes->merge(['style' => 'max-width:100%;height:auto']) }}
        />
    </x-capell-block-library::picture-link>
@endif
