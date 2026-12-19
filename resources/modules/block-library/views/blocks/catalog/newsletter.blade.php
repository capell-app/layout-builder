@props(['asset', 'meta' => [], 'summary' => null, 'title' => null, 'url' => null])

@php
    // The form needs the Newsletter package; without it the block falls back to a link the editor chose.
    $canSubscribe = \Illuminate\Support\Facades\Route::has('capell-newsletter.subscribe')
        && \Illuminate\Support\Facades\View::exists('capell-newsletter::components.subscribe-form');
    $buttonLabel = filled($meta['button_label'] ?? null) ? $meta['button_label'] : __('capell-layout-builder::blocks.buttons.subscribe');
    $note = filled($meta['note'] ?? null) ? $meta['note'] : null;
@endphp

@include('capell-block-library::blocks.tokens')

<section
    {{ $attributes->merge(['class' => 'section section-newsletter rounded-[var(--capell-block-radius,0.625rem)] border border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] bg-[var(--capell-block-surface-muted,light-dark(#f5f5f4,#292524))] p-[calc(2rem*var(--capell-block-density,1))] text-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]']) }}
>
    <div class="grid gap-6 md:grid-cols-2 md:items-center">
        <div>
            @if ($title)
                <h2
                    class="text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold"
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
        </div>

        <div>
            @if ($canSubscribe)
                {{-- Resolved at render time so this view still compiles when the Newsletter package is absent. --}}
                <x-dynamic-component
                    component="capell-newsletter::subscribe-form"
                    :ask-for-name="false"
                    class="capell-block-newsletter-form flex flex-col gap-3 [&_input[type=email]]:w-full [&_input[type=email]]:rounded-[var(--capell-block-radius,0.625rem)] [&_input[type=email]]:border [&_input[type=email]]:border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] [&_input[type=email]]:bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] [&_input[type=email]]:px-4 [&_input[type=email]]:py-3 [&_button]:rounded-[var(--capell-block-radius,0.625rem)] [&_button]:bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] [&_button]:px-5 [&_button]:py-3 [&_button]:font-semibold [&_button]:text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))]"
                />
            @elseif ($url)
                <a
                    href="{{ $url }}"
                    class="inline-flex rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] px-5 py-3 font-semibold text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]"
                >
                    {{ $buttonLabel }}
                </a>
            @endif

            @if ($note)
                <p class="mt-3 text-sm text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $note }}</p>
            @endif
        </div>
    </div>
</section>
