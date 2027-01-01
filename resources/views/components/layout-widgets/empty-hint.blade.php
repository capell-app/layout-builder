{{-- Drawn only in the editor and the preview. Visitors get nothing in place of an empty widget. --}}
<p
    role="note"
    class="capell-empty-widget-hint"
    data-capell-fill="{{ $fill }}"
    style="margin: 0.5rem 1rem; border: 1px dashed currentcolor; border-radius: 0.375rem; padding: 0.75rem 1rem; font-size: 0.875rem; opacity: 0.8"
>
    <strong>{{ $name }}:</strong>
    {{ $message }}
    @if ($isLink && $url !== null)
        <a
            href="{{ $url }}"
            target="_top"
            style="text-decoration: underline"
            >{{ __('capell-layout-builder::message.empty_widget_fill_in') }}</a
        >
    @elseif ($isLink)
        <span
            style="text-decoration: underline; cursor: pointer"
            >{{ __('capell-layout-builder::message.empty_widget_fill_in') }}</span
        >
    @endif
</p>
