{{-- Read-only: each item opens the full-screen visual editor at its place. --}}
@if ($items === [])
    <p
        class="layout-builder-outline-note"
        data-layout-builder-surface="page-area-empty"
    >
        {{ __('capell-layout-builder::message.page_area_empty') }}
    </p>
@else
    <ol class="layout-builder-outline-widgets">
        @foreach ($items as $item)
            <li data-layout-builder-outline-widget>
                <a
                    href="{{ $item['url'] }}"
                    @class(['layout-builder-outline-link', 'layout-builder-outline-link-missing' => $item['missing']])
                >
                    {{ $item['label'] }}
                </a>
            </li>
        @endforeach
    </ol>
@endif
