@php
    use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
@endphp

<div
    class="layout-builder-breakpoint-controls layout-builder-command-group"
    role="group"
    aria-label="{{ __('capell-layout-builder::button.preview_device') }}"
    data-layout-builder-surface="breakpoint-controls"
>
    <div class="layout-builder-breakpoint-segment">
        @foreach (LayoutBreakpoint::cases() as $shortcutIndex => $breakpoint)
            @php
                        $breakpointLabel = __('capell-layout-builder::button.' . $breakpoint->value);
                        $shortcutKey = (string) ($shortcutIndex + 1);
                    @endphp

            <button
                type="button"
                class="layout-builder-breakpoint-button"
                data-layout-builder-action="preview-{{ $breakpoint->value }}"
                x-on:click="setActiveBreakpointPreview(@js($breakpoint->value))"
                x-bind:aria-pressed="activeBreakpoint === @js($breakpoint->value)"
                title="{{ $breakpointLabel }} - {{ $shortcutKey }}"
            >
                @svg(match ($breakpoint) {
                            LayoutBreakpoint::Desktop => 'heroicon-o-computer-desktop',
                            LayoutBreakpoint::Tablet => 'heroicon-o-device-tablet',
                            LayoutBreakpoint::Mobile => 'heroicon-o-device-phone-mobile',
                        }, 'h-4 w-4')
                <span class="layout-builder-breakpoint-label">
                    {{ $breakpointLabel }}
                </span>
            </button>
        @endforeach
    </div>
</div>
