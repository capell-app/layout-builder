@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $logos = is_array($meta['logos'] ?? null) ? $meta['logos'] : [];
    // A section that was a comparison still holds its list of columns under this name.
    $columns = is_scalar($meta['columns'] ?? null) ? (string) $meta['columns'] : '4';
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-logos']) }}>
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

    <div
        @class(['grid gap-4', 'grid-cols-2' => true, 'md:grid-cols-3' => $columns === '3', 'md:grid-cols-4' => $columns === '4'])
    >
        @foreach ($logos as $logo)
            @php
                $image = is_array($logo['image'] ?? null) && filled($logo['image']['url'] ?? null) ? $logo['image'] : null;
                $logoUrl = filled($logo['url'] ?? null) ? $logo['url'] : null;
                $imageWidth = is_array($image) && is_int($image['width'] ?? null) ? $image['width'] : null;
                $imageHeight = is_array($image) && is_int($image['height'] ?? null) ? $image['height'] : null;
            @endphp

            <{{ $logoUrl ? 'a' : 'div' }}
                @if ($logoUrl)
                    href="{{ $logoUrl }}"
                @endif
                @if ($image && ($image['alt'] ?? null) === '' && filled($logo['name'] ?? null) && $logoUrl)
                    aria-label="{{ $logo['name'] }}"
                @endif
                class="flex min-h-24 items-center justify-center rounded-[var(--capell-block-radius,0.625rem)] border border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] px-6 text-center text-lg font-semibold text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]"
            >
                @if ($image)
                    <img
                        src="{{ $image['url'] }}"
                        alt="{{ $logoUrl === null && ($image['alt'] ?? null) === '' ? ($logo['name'] ?? '') : ($image['alt'] ?? ($logo['name'] ?? '')) }}"
                        @if ($imageWidth && $imageHeight)
                            width="{{ $imageWidth }}"
                            height="{{ $imageHeight }}"
                        @endif
                        class="max-h-14 w-auto max-w-full object-contain"
                        loading="lazy"
                    />
                @else
                    {{ $logo['name'] ?? '' }}
                @endif
            </{{ $logoUrl ? 'a' : 'div' }}>
        @endforeach
    </div>
</section>
