<?php

declare(strict_types=1);
use Simtabi\Laranail\AuthKit\Social\Tests\TestCase;

uses(TestCase::class, Illuminate\Foundation\Testing\LazilyRefreshDatabase::class)->in('Feature', 'Architecture');

/**
 * A session-less sign-in attempt, recorded as the API's redirect leg would record it.
 *
 * For tests that fake the provider: Socialite::fake()'s driver puts no `state` in its URL, so the
 * redirect leg cannot be driven through it. `$session` is what the driver kept, which the callback
 * hands back to it -- a real driver checks its `state` there.
 *
 * @return array{state: string, binding: string}
 */
function apiSignInAttempt(string $provider, ?string $state = null): array
{
    $state ??= bin2hex(random_bytes(20));

    return [
        'state'   => $state,
        'binding' => app(Simtabi\Laranail\AuthKit\Social\Services\ApiSignInAttempts::class)->issue(
            state: $state,
            provider: $provider,
            guard: Simtabi\Laranail\AuthKit\Support\AuthKit::guard(),
            session: ['state' => $state],
            pkce: false,
        ),
    ];
}

/** Make Google's code exchange fail with `$failure`, as an outage or a provider error would. */
function unreachableGoogle(Throwable $failure): void
{
    Simtabi\Laranail\AuthKit\Social\Tests\Support\UnreachableGoogleProvider::$failure = $failure;

    // Stateless only so the redirect leg needs no session; the exchange it fails is overridden anyway.
    Laravel\Socialite\Facades\Socialite::extend('google', fn () => (new Simtabi\Laranail\AuthKit\Social\Tests\Support\UnreachableGoogleProvider(
        request(),
        'client-id',
        Simtabi\Laranail\Package\Tools\Testing\TestCredentials::secret('client'),
        'https://app.test/auth/social/google/callback',
    ))->stateless());
}
