@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $images = array_values(array_filter(
        is_array($meta['images'] ?? null) ? $meta['images'] : [],
        static fn (mixed $item): bool => is_array($item) && is_array($item['image'] ?? null) && filled($item['image']['url'] ?? null),
    ));
    $columns = (string) ($meta['columns'] ?? '3');
    $masonry = ($meta['layout'] ?? 'grid') === 'masonry';
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-gallery']) }}>
    @if ($title || $summary)
        <header class="mb-8">
            @if ($title)
                <h2
                    class="text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold text-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]"
                >
                    {{ $title }}
                </h2>
            @endif

            @if ($summary)
                <div
                    class="mt-3 text-lg text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]"
                >
                    @safeBlockHtml($summary)
                </div>
            @endif
        </header>
    @endif

    @if ($images !== [])
        <ul
            role="list"
            @class([
                'grid grid-cols-1 gap-[calc(1rem*var(--capell-block-density,1))] sm:grid-cols-2' => ! $masonry,
                'md:grid-cols-3' => ! $masonry && $columns === '3',
                'md:grid-cols-4' => ! $masonry && $columns === '4',
                'columns-1 gap-[calc(1rem*var(--capell-block-density,1))] sm:columns-2' => $masonry,
                'md:columns-3' => $masonry && $columns === '3',
                'md:columns-4' => $masonry && $columns === '4',
            ])
        >
            @foreach ($images as $item)
                <li
                    @class(['mb-[calc(1rem*var(--capell-block-density,1))] break-inside-avoid' => $masonry])
                >
                    <figure
                        class="overflow-hidden rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-surface-muted,light-dark(#f5f5f4,#292524))]"
                    >
                        <img
                            src="{{ $item['image']['url'] }}"
                            alt="{{ $item['image']['alt'] ?? '' }}"
                            @if (is_int($item['image']['width'] ?? null) && is_int($item['image']['height'] ?? null))
                                width="{{ $item['image']['width'] }}"
                                height="{{ $item['image']['height'] }}"
                            @endif
                            loading="lazy"
                            decoding="async"
                            @class(['block w-full', 'aspect-[4/3] object-cover' => ! $masonry, 'h-auto' => $masonry])
                        />

                        @if (filled($item['caption'] ?? null))
                            <figcaption
                                class="p-[calc(0.75rem*var(--capell-block-density,1))] text-sm text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]"
                            >
                                {{ $item['caption'] }}
                            </figcaption>
                        @endif
                    </figure>
                </li>
            @endforeach
        </ul>
    @endif
</section>
