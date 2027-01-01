@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $features = is_array($meta['features'] ?? null) ? $meta['features'] : [];
    // A section that was a comparison still holds its list of columns under this name.
    $columns = is_scalar($meta['columns'] ?? null) ? (string) $meta['columns'] : '3';
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-features']) }}>
    @if ($title || $summary)
        <header class="mb-8">
            @if ($title)
                <h2
                    class="text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold"
                >
                    {{ $title }}
                </h2>
            @endif

            @if ($summary)
                <div class="mt-3 text-lg opacity-80">
                    @safeBlockHtml($summary)
                </div>
            @endif
        </header>
    @endif

    <div
        @class(['grid gap-5', 'md:grid-cols-2' => $columns === '2', 'md:grid-cols-3' => $columns === '3', 'md:grid-cols-4' => $columns === '4'])
    >
        @foreach ($features as $feature)
            <article
                class="rounded-[var(--capell-block-radius,0.625rem)] border border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] p-[calc(1.5rem*var(--capell-block-density,1))] text-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]"
            >
                @if (filled($feature['icon'] ?? null))
                    {!! svg($feature['icon'], 'mb-4 h-7 w-7 text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]')->toHtml() !!}
                @endif

                <h3 class="text-lg font-semibold">
                    {{ $feature['heading'] ?? '' }}
                </h3>

                @if (filled($feature['description'] ?? null))
                    <p class="mt-2 whitespace-pre-line text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $feature['description'] }}</p>
                @endif

                @if (filled($feature['url'] ?? null))
                    <a
                        href="{{ $feature['url'] }}"
                        class="mt-4 inline-flex font-semibold text-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))] hover:underline"
                    >
                        {{ __('capell-layout-builder::blocks.buttons.read_more') }}
                    </a>
                @endif
            </article>
        @endforeach
    </div>
</section>
