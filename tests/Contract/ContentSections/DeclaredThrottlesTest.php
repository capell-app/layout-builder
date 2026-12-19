<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

// Layout Builder's own public routes share a custom middleware, so the manifest cannot use
// security.throttles; this holds the public section fragment route to its named limiter.
it('rate limits the public section fragment route', function (): void {
    $route = Route::getRoutes()->getByName('capell-content-sections.fragments.show');
    $limiter = RateLimiter::limiter('capell-content-sections-fragment');

    expect($route?->gatherMiddleware())->toContain('throttle:capell-content-sections-fragment')
        ->and($limiter)->not->toBeNull();

    throw_unless($limiter instanceof Closure, LogicException::class, 'The fragment limiter is not registered.');

    $limits = $limiter(Request::create('/'));
    $limit = is_array($limits) ? $limits[0] : $limits;

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(120)
        ->and($limit->decaySeconds)->toBe(60);
});
