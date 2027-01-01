@props(['asset', 'meta' => [], 'summary' => null, 'title' => null, 'url' => null])

@php
    $image = is_array($meta['image'] ?? null) && filled($meta['image']['url'] ?? null) ? $meta['image'] : null;
    $mediaFirst = ($meta['media_position'] ?? 'right') === 'left';
    $buttonLabel = filled($meta['button_label'] ?? null) ? $meta['button_label'] : __('capell-layout-builder::blocks.buttons.read_more');
@endphp

@include('capell-block-library::blocks.tokens')

<section
    {{ $attributes->merge(['class' => 'section section-media-split text-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]']) }}
>
    <div
        class="grid gap-[calc(2rem*var(--capell-block-density,1))] md:grid-cols-2 md:items-center"
    >
        <div @class(['md:order-2' => $mediaFirst])>
            @if ($title)
                <h2
                    class="text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold"
                >
                    {{ $title }}
                </h2>
            @endif

            @if ($summary)
                <div
                    class="mt-4 text-lg text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]"
                >
                    @safeBlockHtml($summary)
                </div>
            @endif

            @if ($url)
                <a
                    href="{{ $url }}"
                    class="mt-6 inline-flex rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] px-5 py-3 font-semibold text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]"
                >
                    {{ $buttonLabel }}
                </a>
            @endif
        </div>

        @if ($image)
            <figure
                @class(['overflow-hidden rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-surface-muted,light-dark(#f5f5f4,#292524))]', 'md:order-1' => $mediaFirst])
            >
                <x-capell-block-library::picture-link :url="$url">
                    <img
                        src="{{ $image['url'] }}"
                        alt="{{ $image['alt'] ?? '' }}"
                        @if (is_int($image['width'] ?? null) && is_int($image['height'] ?? null))
                            width="{{ $image['width'] }}"
                            height="{{ $image['height'] }}"
                        @endif
                        loading="lazy"
                        decoding="async"
                        class="block h-auto w-full object-cover"
                    />
                </x-capell-block-library::picture-link>
            </figure>
        @endif
    </div>
</section>
