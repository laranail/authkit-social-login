<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Simtabi\Laranail\AuthKit\Social\Support\SocialWebRoutes;

it('throttles the browser redirect and callback under one named limiter', function (string $name): void {
    $route = Route::getRoutes()->getByName($name);

    expect($route?->gatherMiddleware())->toContain('throttle:' . SocialWebRoutes::SIGN_IN_THROTTLE);
})->with(['laranail-social.social.redirect', 'laranail-social.social.callback']);

it('allows sixty a minute from one address by default', function (): void {
    $limit = RateLimiter::limiter(SocialWebRoutes::SIGN_IN_THROTTLE)(request());

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(60);
});

it('refuses once the limit is spent', function (): void {
    config()->set('laranail.authkit-social-login.web.throttle_per_minute', 2);

    $this->get('/auth/social/google/callback?error=denied');
    $this->get('/auth/social/google/callback?error=denied');

    $this->get('/auth/social/google/callback?error=denied')->assertStatus(429);
});
