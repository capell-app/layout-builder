@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $milestones = is_array($meta['milestones'] ?? null) ? $meta['milestones'] : [];
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-timeline']) }}>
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

    <ol
        class="relative space-y-6 border-l border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] pl-6"
    >
        @foreach ($milestones as $milestone)
            <li>
                <span
                    class="absolute -left-2 mt-2 h-4 w-4 rounded-full bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))]"
                ></span>
                <p class="text-sm font-semibold tracking-wide text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))] uppercase">
                    {{ $milestone['date'] ?? '' }}
                </p>
                <h3 class="mt-1 text-lg font-semibold">
                    {{ $milestone['heading'] ?? '' }}
                </h3>

                @if (filled($milestone['description'] ?? null))
                    <p class="mt-2 whitespace-pre-line text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $milestone['description'] }}</p>
                @endif
            </li>
        @endforeach
    </ol>
</section>
