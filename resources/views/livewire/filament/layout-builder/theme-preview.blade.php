@php
    $colour = static fn (string $key, string $fallback): string => is_string($profile[$key] ?? null) && preg_match('/\A#[0-9a-fA-F]{3,8}\z/', $profile[$key]) === 1 ? $profile[$key] : $fallback;
    $radius = $profile['radius'] ?? 'md';
    $radius = $radius instanceof BackedEnum ? $radius->value : $radius;
    $corner = ['none' => '0', 'sm' => '.25rem', 'md' => '.5rem', 'lg' => '1rem', 'xl' => '1.5rem'][is_string($radius) ? $radius : 'md'] ?? '.5rem';
@endphp

<div
    data-layout-builder-surface="theme-preview"
    style="background: {{ $colour('surfaceColor', '#ffffff') }}; color: {{ $colour('foregroundColor', '#111827') }}; border: 1px solid {{ $colour('neutralColor', '#111827') }}; border-radius: {{ $corner }}; padding: 1rem;"
>
    <p style="font-size: 1.125rem; font-weight: 600">
        {{ __('capell-layout-builder::message.theme_preview_heading') }}
    </p>
    <p style="margin-top: 0.25rem; font-size: 0.875rem">
        {{ __('capell-layout-builder::message.theme_preview_text') }}
    </p>
    <div style="margin-top: 0.75rem; display: flex; gap: 0.5rem">
        <span
            style="background: {{ $colour('primaryColor', '#1a2d6d') }}; border-radius: {{ $corner }}; width: 6rem; height: 2rem"
        ></span>
        <span
            style="background: {{ $colour('accentColor', '#92400e') }}; border-radius: {{ $corner }}; width: 6rem; height: 2rem"
        ></span>
    </div>
</div>
