@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@include('capell-block-library::blocks.tokens')

@php
    // Paragraphs and list entries keep a line of their own once their tags are taken off.
    $quote = trim((string) preg_replace('/\n\s*/', "\n", strip_tags((string) preg_replace('#</(p|li|h[1-6]|blockquote)>#i', "$0\n", (string) $summary))));
@endphp

<figure {{ $attributes->merge(['class' => 'section section-testimonial']) }}>
    <blockquote
        class="text-2xl leading-relaxed font-medium whitespace-pre-line"
    >
        “{{ filled($meta['quote'] ?? null) ? $meta['quote'] : $quote }}”
    </blockquote>
    <figcaption class="mt-6">
        <x-capell-block-library::picture
            :image="$meta['image'] ?? null"
            sizes="5rem"
            style="width:5rem;height:5rem;object-fit:cover;border-radius:9999px;margin-bottom:0.75rem"
        />

        <p class="font-semibold">{{ $meta['author'] ?? $title }}</p>

        @foreach (array_filter([$meta['position'] ?? null, $meta['company'] ?? null], 'filled') as $detail)
            <p class="text-sm text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $detail }}</p>
        @endforeach

        @if (filled($meta['role'] ?? null))
            <p class="text-sm text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $meta['role'] }}</p>
        @endif
    </figcaption>
</figure>
