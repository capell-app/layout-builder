@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $stats = is_array($meta['stats'] ?? null) ? $meta['stats'] : [];
    // A section that was a comparison still holds its list of columns under this name.
    $columns = is_scalar($meta['columns'] ?? null) ? (string) $meta['columns'] : '4';
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-stats']) }}>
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
        @class(['grid gap-4', 'md:grid-cols-2' => $columns === '2', 'md:grid-cols-3' => $columns === '3', 'md:grid-cols-4' => $columns === '4'])
    >
        @foreach ($stats as $stat)
            <article
                class="rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-surface-muted,light-dark(#f5f5f4,#292524))] p-[calc(1.25rem*var(--capell-block-density,1))]"
            >
                <p class="text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold">{{ $stat['value'] ?? '' }}</p>
                <h3 class="mt-2 font-semibold">{{ $stat['label'] ?? '' }}</h3>

                @if (filled($stat['description'] ?? null))
                    <p class="mt-2 text-sm whitespace-pre-line text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $stat['description'] }}</p>
                @endif
            </article>
        @endforeach
    </div>
</section>
