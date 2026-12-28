{{-- One closed group: a line that is a button, and the fields under it. Whether it is open is remembered in this
     browser for the person who is signed in, and only when they opened or closed it themselves. --}}
@php
    use Filament\Facades\Filament;
    use Illuminate\Support\Js;

    $rememberAs = 'capell-layout-builder:group:' . (Filament::auth()->id() ?? 'guest') . ':' . $name;
@endphp

<section
    x-data="{
        open: false,
        init() {
            try {
                this.open = window.localStorage.getItem({{ Js::from($rememberAs) }}) === 'open'
            } catch (error) {
                // Storage can be unavailable; the group then starts closed.
            }
        },
        toggle() {
            this.open = ! this.open

            try {
                this.open
                    ? window.localStorage.setItem({{ Js::from($rememberAs) }}, 'open')
                    : window.localStorage.removeItem({{ Js::from($rememberAs) }})
            } catch (error) {
                // Storage can be unavailable; the choice then lasts for this visit only.
            }
        },
    }"
    x-id="['layout-builder-inspector-group']"
    x-on:expand="open = true"
    data-layout-builder-surface="inspector-group"
    {{ ($attributes ?? new \Illuminate\View\ComponentAttributeBag)->class(['layout-builder-inspector-group']) }}
>
    <h4 class="layout-builder-inspector-group-heading">
        <button
            type="button"
            class="layout-builder-inspector-group-button"
            aria-expanded="false"
            x-bind:aria-expanded="open.toString()"
            x-bind:aria-controls="$id('layout-builder-inspector-group')"
            x-on:click="toggle()"
        >
            <span class="layout-builder-inspector-group-name">{{ $name }}</span>

            @if ($value !== '')
                <span
                    class="layout-builder-inspector-group-value"
                    title="{{ $value }}"
                >
                    {{ $value }}
                </span>
            @endif

            @svg('heroicon-m-chevron-down', 'layout-builder-inspector-group-chevron', ['aria-hidden' => 'true'])
        </button>
    </h4>

    <div
        x-bind:id="$id('layout-builder-inspector-group')"
        x-show="open"
        x-cloak
        class="layout-builder-inspector-group-fields"
    >
        @foreach ($fields as $schema)
            {{ $schema }}
        @endforeach
    </div>
</section>
