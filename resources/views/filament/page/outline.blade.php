@php
    $outline = is_array($outline ?? null) ? $outline : [];
@endphp

{{-- Read-only: each link opens the full-screen visual editor at that container or widget. --}}
<nav
    class="layout-builder-outline"
    aria-label="{{ __('capell-layout-builder::tab.outline') }}"
    data-layout-builder-surface="page-outline"
>
    @if ($outline === [])
        <p class="layout-builder-outline-note" data-layout-builder-surface="page-outline-empty">
            {{ __('capell-layout-builder::message.page_outline_empty') }}
        </p>
    @else
        <ol class="layout-builder-outline-sections">
            @foreach ($outline as $section)
                <li data-layout-builder-outline-section>
                    <a
                        href="{{ $section['url'] }}"
                        class="layout-builder-outline-link layout-builder-outline-section-link"
                    >
                        {{ $section['label'] }}
                    </a>

                    @if ($section['widgets'] === [])
                        <p class="layout-builder-outline-note">
                            {{ trans_choice('capell-layout-builder::message.container_widget_count', 0) }}
                        </p>
                    @else
                        <ol class="layout-builder-outline-widgets">
                            @foreach ($section['widgets'] as $widget)
                                <li data-layout-builder-outline-widget>
                                    <a
                                        href="{{ $widget['url'] }}"
                                        @class(['layout-builder-outline-link', 'layout-builder-outline-link-missing' => $widget['missing']])
                                    >
                                        {{ $widget['label'] }}
                                    </a>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</nav>
