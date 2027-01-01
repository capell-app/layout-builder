@foreach ($actions as $action)
    @continue(blank($action['label'] ?? null))

    @if (($action['type'] ?? '') === 'public_action' && Route::has('capell-public-actions.submit') && filled($action['public_action_key'] ?? null))
        @php
            $payload = array_filter([
                'area' => $action['access_gate_area'] ?? null,
                'requested_url' => url()->current(),
                'redirect' => $action['redirect'] ?? null,
                'source_type' => 'section_action',
            ], static fn (mixed $payloadValue): bool => $payloadValue !== null && $payloadValue !== '');
        @endphp

        <form
            method="post"
            action="{{ route('capell-public-actions.submit', ['action' => $action['public_action_key']]) }}"
            class="inline-flex"
        >
            @csrf

            @foreach ($payload as $payloadKey => $payloadValue)
                @if (is_string($payloadKey) && is_scalar($payloadValue) && filled((string) $payloadValue))
                    <input
                        type="hidden"
                        name="{{ $payloadKey }}"
                        value="{{ (string) $payloadValue }}"
                    />
                @endif
            @endforeach

            <button
                type="submit"
                class="inline-flex rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] px-5 py-3 font-semibold text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))]"
            >
                {{ $action['label'] ?? '' }}
            </button>
        </form>
        @continue
    @endif

    @if (($action['type'] ?? '') === 'public_action' || blank($action['url'] ?? null))
        @continue
    @endif

    <a
        href="{{ $action['url'] }}"
        class="inline-flex rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] px-5 py-3 font-semibold text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))]"
    >
        {{ $action['label'] ?? '' }}
    </a>
@endforeach
