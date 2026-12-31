<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Workbench\App\Models\User;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

// Socialite builds one driver per provider and keeps it for the life of the process. A driver that
// has resolved a person returns that person from `user()` again without reading the request, so in a
// long-running worker the next callback was signed in as whoever completed the last one.

/** A real Google driver, cached by Socialite as in production, whose HTTP answers are scripted. */
function scriptedGoogle(string $sub, string $email): void
{
    $handler = new MockHandler([
        new Response(200, [], (string) json_encode(['access_token' => TestCredentials::secret('provider'), 'expires_in' => 3600])),
        new Response(200, [], (string) json_encode(['sub' => $sub, 'email' => $email, 'email_verified' => true, 'name' => 'First Person'])),
    ]);

    Socialite::extend('google', fn () => (new GoogleProvider(
        request(),
        'client-id',
        TestCredentials::secret('client'),
        'https://app.test/auth/social/google/callback',
    ))->setHttpClient(new Client(['handler' => HandlerStack::create($handler)])));
}

beforeEach(function (): void {
    Route::get('/login', fn () => 'login')->middleware('web')->name('login');
    Route::getRoutes()->refreshNameLookups();
    scriptedGoogle('first-person', 'first@example.com');
});

function signFirstPersonIn(Simtabi\Laranail\AuthKit\Social\Tests\TestCase $test): User
{
    $test->withSession(['state' => 'first-state'])
        ->get('/auth/social/google/callback?code=first-code&state=first-state')
        ->assertRedirect();

    $first = User::query()->where('email', 'first@example.com')->firstOrFail();
    $test->assertAuthenticatedAs($first);

    auth()->guard('web')->logout();
    $test->flushSession();

    return $first;
}

it('does not sign the next browser callback in as the previous person', function (): void {
    signFirstPersonIn($this);

    // Somebody else, with no sign-in of their own under way and a made-up code.
    $this->get('/auth/social/google/callback?code=made-up&state=made-up')->assertRedirect('/login');

    $this->assertGuest();
});

it('does not give an API client a token for the person the last browser callback resolved', function (): void {
    signFirstPersonIn($this);

    $response = $this->postJson('/api/auth/social/google/callback', ['code' => 'made-up', ...apiSignInAttempt('google')]);

    expect($response->json('data.token'))->toBeNull();
});
