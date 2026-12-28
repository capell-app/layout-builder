@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@php
    $columns = is_array($meta['columns'] ?? null) ? $meta['columns'] : [];
    $rows = is_array($meta['rows'] ?? null) ? $meta['rows'] : [];
@endphp

@include('capell-block-library::blocks.tokens')

<section {{ $attributes->merge(['class' => 'section section-comparison']) }}>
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

    <div class="overflow-x-auto">
        <table class="w-full border-collapse">
            <thead>
                <tr>
                    <th class="border p-3 text-left"></th>
                    @foreach ($columns as $column)
                        <th
                            @class(['border p-3 text-left', 'bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))]' => (bool) ($column['highlighted'] ?? false)])
                        >
                            {{ $column['heading'] ?? '' }}
                            @if (filled($column['description'] ?? null))
                                <span
                                    class="section mt-1 text-xs font-normal whitespace-pre-line opacity-75"
                                    >{{ $column['description'] }}</span
                                >
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <th class="border p-3 text-left">
                            {{ $row['label'] ?? '' }}
                        </th>
                        @foreach (explode('|', (string) ($row['values'] ?? '')) as $value)
                            <td class="border p-3">{{ trim($value) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
