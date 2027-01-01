@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $tabs = is_array($meta['tabs'] ?? null) ? array_values($meta['tabs']) : [];
    $group = 'section-tabs-' . substr(hash('xxh128', (string) json_encode($tabs, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 8);
@endphp

@include('capell-block-library::blocks.tokens')

<section
    {{ $attributes->merge(['class' => 'section section-tabs']) }}
    x-data="{ activeTab: 0 }"
>
    @if ($title || $summary)
        <header class="mb-6">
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
        class="rounded-[var(--capell-block-radius,0.625rem)] border border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] p-2"
    >
        <div
            class="flex flex-wrap gap-2"
            role="tablist"
        >
            @foreach ($tabs as $tab)
                <button
                    type="button"
                    class="rounded-[var(--capell-block-radius,0.625rem)] px-4 py-2 font-semibold"
                    :class="activeTab === {{ $loop->index }} ? 'bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))]' : 'text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]'"
                    id="{{ $group }}-tab-{{ $loop->index }}"
                    role="tab"
                    :aria-selected="activeTab === {{ $loop->index }} ? 'true' : 'false'"
                    aria-controls="{{ $group }}-panel-{{ $loop->index }}"
                    @click="activeTab = {{ $loop->index }}"
                >
                    {{ $tab['label'] ?? '' }}
                </button>
            @endforeach
        </div>

        <div class="mt-4 space-y-3">
            @foreach ($tabs as $tab)
                <article
                    id="{{ $group }}-panel-{{ $loop->index }}"
                    class="rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-surface-muted,light-dark(#f5f5f4,#292524))] p-[calc(1.25rem*var(--capell-block-density,1))]"
                    role="tabpanel"
                    aria-labelledby="{{ $group }}-tab-{{ $loop->index }}"
                    x-show="activeTab === {{ $loop->index }}"
                    x-cloak
                >
                    <h3 class="mb-2 font-semibold">
                        {{ $tab['label'] ?? '' }}
                    </h3>
                    <div class="prose max-w-[var(--capell-block-measure,68ch)]">
                        @safeBlockHtml($tab['content'] ?? '')
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>
