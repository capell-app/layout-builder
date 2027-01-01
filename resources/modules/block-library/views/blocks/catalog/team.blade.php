@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $members = is_array($meta['members'] ?? null) ? $meta['members'] : [];
    // A section that was a comparison still holds its list of columns under this name.
    $columns = is_scalar($meta['columns'] ?? null) ? (string) $meta['columns'] : '3';
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-team']) }}>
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
        @class(['grid gap-5', 'md:grid-cols-2' => $columns === '2', 'md:grid-cols-3' => $columns === '3', 'md:grid-cols-4' => $columns === '4'])
    >
        @foreach ($members as $member)
            <article
                class="rounded-[var(--capell-block-radius,0.625rem)] border border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))] bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] p-[calc(1.5rem*var(--capell-block-density,1))]"
            >
                @php
                    $image = is_array($member['image'] ?? null) && filled($member['image']['url'] ?? null) ? $member['image'] : null;
                @endphp

                @if ($image)
                    <x-capell-block-library::picture-link
                        :url="$member['url'] ?? null"
                        class="w-fit"
                    >
                        <img
                            src="{{ $image['url'] }}"
                            alt="{{ $image['alt'] ?? '' }}"
                            @if (is_int($image['width'] ?? null) && is_int($image['height'] ?? null))
                                width="{{ $image['width'] }}"
                                height="{{ $image['height'] }}"
                            @endif
                            class="mb-4 h-16 w-16 rounded-full object-cover"
                            loading="lazy"
                        />
                    </x-capell-block-library::picture-link>
                @else
                    <div
                        class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-[var(--capell-block-surface-muted,light-dark(#f5f5f4,#292524))] text-xl font-bold"
                    >
                        {{ str($member['name'] ?? '')->substr(0, 1)->upper() }}
                    </div>
                @endif
                <h3 class="text-lg font-semibold">
                    {{ $member['name'] ?? '' }}
                </h3>

                @if (filled($member['role'] ?? null))
                    <p class="text-sm font-medium text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $member['role'] }}</p>
                @endif

                @if (filled($member['bio'] ?? null))
                    <p class="mt-3 whitespace-pre-line text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]">{{ $member['bio'] }}</p>
                @endif

                @if (filled($member['url'] ?? null))
                    <a
                        href="{{ $member['url'] }}"
                        class="mt-4 inline-flex font-semibold hover:underline"
                    >
                        {{ __('capell-layout-builder::blocks.buttons.read_more') }}
                    </a>
                @endif
            </article>
        @endforeach
    </div>
</section>
