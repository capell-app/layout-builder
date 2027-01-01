@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $plans = is_array($meta['plans'] ?? null) ? $meta['plans'] : [];
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-pricing']) }}>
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
                <div class="mt-3 max-w-3xl text-lg opacity-80">
                    @safeBlockHtml($summary)
                </div>
            @endif
        </header>
    @endif

    <div class="grid gap-5 md:grid-cols-3">
        @foreach ($plans as $plan)
            <article
                @class(['flex flex-col rounded-[var(--capell-block-radius,0.625rem)] border bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] p-[calc(1.5rem*var(--capell-block-density,1))] text-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]', 'border-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] shadow-lg' => (bool) ($plan['highlighted'] ?? false), 'border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))]' => ! (bool) ($plan['highlighted'] ?? false)])
            >
                <h3 class="text-xl font-semibold">{{ $plan['name'] ?? '' }}</h3>
                <p class="mt-4 text-4xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold">
                    {{ $plan['price'] ?? '' }}
                    @if (filled($plan['period'] ?? null))
                        <span
                            class="text-base font-medium text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]"
                        >
                            /{{ $plan['period'] }}
                        </span>
                    @endif
                </p>

                @if (filled($plan['description'] ?? null))
                    <p class="mt-3 whitespace-pre-line text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $plan['description'] }}</p>
                @endif

                @if (filled($plan['features'] ?? null))
                    <ul class="mt-5 space-y-2 text-sm">
                        @foreach (preg_split('/\r\n|\r|\n/', (string) $plan['features']) as $feature)
                            <li class="flex gap-2">
                                <span aria-hidden="true">✓</span>
                                <span>{{ $feature }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if (filled($plan['action_label'] ?? null) && filled($plan['action_url'] ?? null))
                    {{-- Held to the foot of the card, so the buttons of plans side by side stand on one line. --}}
                    <div class="mt-auto pt-6">
                        <a
                            href="{{ $plan['action_url'] }}"
                            class="inline-flex w-full justify-center rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] px-4 py-3 font-semibold text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))]"
                        >
                            {{ $plan['action_label'] }}
                        </a>
                    </div>
                @endif
            </article>
        @endforeach
    </div>
</section>
