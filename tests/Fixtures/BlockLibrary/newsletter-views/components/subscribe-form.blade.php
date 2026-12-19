<form
    method="post"
    action="{{ route('capell-newsletter.subscribe') }}"
    {{ $attributes->class(['capell-newsletter-subscribe']) }}
>
    <input
        type="email"
        name="email"
    /><button type="submit">Join</button>
</form>
