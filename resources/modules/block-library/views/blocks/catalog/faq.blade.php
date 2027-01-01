@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $questions = is_array($meta['questions'] ?? null) ? $meta['questions'] : [];
    $firstOpen = (bool) ($meta['first_open'] ?? false);
    $group = 'faq-' . substr(hash('xxh128', (string) json_encode([$questions, $meta['capell_block_library_instance'] ?? 0], JSON_INVALID_UTF8_SUBSTITUTE)), 0, 8);
@endphp

@include('capell-block-library::blocks.tokens')

<section
    {{ $attributes->merge(['class' => 'section section-faq']) }}
    x-data="{ openQuestion: {{ $firstOpen ? '0' : 'null' }} }"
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

    <div class="space-y-3">
        @foreach ($questions as $question)
            <article
                class="rounded-[var(--capell-block-radius,0.625rem)] border border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))]"
            >
                <button
                    type="button"
                    class="flex w-full cursor-pointer items-center justify-between gap-4 p-[calc(1.25rem*var(--capell-block-density,1))] text-left font-semibold"
                    :aria-expanded="openQuestion === {{ $loop->index }} ? 'true' : 'false'"
                    @if (filled($question['answer'] ?? null))
                        aria-controls="{{ $group }}-panel-{{ $loop->index }}"
                    @endif
                    @click="openQuestion = openQuestion === {{ $loop->index }} ? null : {{ $loop->index }}"
                >
                    <span>{{ $question['question'] ?? '' }}</span>
                    @if (filled($question['answer'] ?? null))
                        <span
                            class="text-xl leading-none transition"
                            :class="{ 'rotate-45': openQuestion === {{ $loop->index }} }"
                            aria-hidden="true"
                        >
                            +
                        </span>
                    @endif
                </button>

                @if (filled($question['answer'] ?? null))
                    <div
                        id="{{ $group }}-panel-{{ $loop->index }}"
                        class="prose px-[calc(1.25rem*var(--capell-block-density,1))] pb-[calc(1.25rem*var(--capell-block-density,1))] max-w-[var(--capell-block-measure,68ch)] text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]"
                        x-show="openQuestion === {{ $loop->index }}"
                        x-cloak
                    >
                        @safeBlockHtml($question['answer'])
                    </div>
                @endif
            </article>
        @endforeach
    </div>
</section>
