@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $counters = is_array($meta['counters'] ?? null) ? $meta['counters'] : [];
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-counter']) }}>
    @if ($title || $summary)
        <header class="mb-8 text-center">
            @if ($title)
                <h2
                    class="text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold"
                >
                    {{ $title }}
                </h2>
            @endif

            @if ($summary)
                <div class="mx-auto mt-3 max-w-3xl text-lg opacity-80">
                    @safeBlockHtml($summary)
                </div>
            @endif
        </header>
    @endif

    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($counters as $counter)
            <article
                class="rounded-[var(--capell-block-radius,0.625rem)] border border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] p-[calc(1.5rem*var(--capell-block-density,1))] text-center"
            >
                @if (filled($counter['icon'] ?? null))
                    {!! svg($counter['icon'], 'mx-auto mb-4 h-8 w-8 text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]')->toHtml() !!}
                @endif

                <p class="text-4xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold">
                    {{ ($counter['prefix'] ?? '') . ($counter['value'] ?? '') . ($counter['suffix'] ?? '') }}
                </p>
                <h3 class="mt-2 font-semibold">
                    {{ $counter['label'] ?? '' }}
                </h3>

                @if (filled($counter['description'] ?? null))
                    <p class="mt-2 text-sm whitespace-pre-line text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $counter['description'] }}</p>
                @endif
            </article>
        @endforeach
    </div>
</section>
