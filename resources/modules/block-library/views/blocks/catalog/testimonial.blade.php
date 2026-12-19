@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@include('capell-block-library::blocks.tokens')

<figure {{ $attributes->merge(['class' => 'section section-testimonial']) }}>
    <blockquote
        class="text-2xl leading-relaxed font-medium whitespace-pre-line"
    >
        “{{ filled($meta['quote'] ?? null) ? $meta['quote'] : strip_tags((string) $summary) }}”
    </blockquote>
    <figcaption class="mt-6">
        <p class="font-semibold">{{ $meta['author'] ?? $title }}</p>

        @if (filled($meta['role'] ?? null))
            <p class="text-sm text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $meta['role'] }}</p>
        @endif
    </figcaption>
</figure>
