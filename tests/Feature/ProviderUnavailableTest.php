<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Workbench\App\Models\User;
use Illuminate\Support\Facades\Route;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Support\Facades\Exceptions;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SocialProviderUnavailableException;

dataset('outages', [
    'the network'      => fn () => new ConnectException('cURL error 7', new GuzzleRequest('POST', 'https://oauth2.googleapis.com/token')),
    'a provider error' => fn () => new ServerException('Bad Gateway', new GuzzleRequest('POST', 'https://oauth2.googleapis.com/token'), new Response(502)),
]);

it('answers 503 on the API callback when the provider cannot be reached', function (Throwable $failure): void {
    Exceptions::fake();
    unreachableGoogle($failure);

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...apiSignInAttempt('google')])
        ->assertStatus(503)
        ->assertJsonPath('status', 'unavailable')
        ->assertJsonPath('message', __('laranail/authkit-social-login::messages.provider_unavailable'));

    // Reported, so an operator sees the outage; and nothing was created on the way.
    Exceptions::assertReported(SocialProviderUnavailableException::class);
    expect(User::query()->count())->toBe(0);
})->with('outages');

it('sends a browser back to sign in with a retry message when the provider cannot be reached', function (Throwable $failure): void {
    // The preset mounts `login`; this package's harness has none, so stand one in.
    Route::get('/login', fn (): string => 'login')->name('login');
    Route::getRoutes()->refreshNameLookups();
    Exceptions::fake();
    unreachableGoogle($failure);

    $this->get('/auth/social/google/callback?code=provider-code')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('laranail/authkit-social-login::messages.provider_unavailable')]);

    $this->assertGuest();
    Exceptions::assertReported(SocialProviderUnavailableException::class);
})->with('outages');

it('answers 503 to a JSON client of the browser callback', function (Throwable $failure): void {
    Exceptions::fake();
    unreachableGoogle($failure);

    $this->getJson('/auth/social/google/callback?code=provider-code')
        ->assertStatus(503)
        ->assertJsonPath('status', 'unavailable');
})->with('outages');

it('still refuses a provider\'s 4xx as a failed sign-in, not an outage', function (): void {
    unreachableGoogle(new GuzzleHttp\Exception\ClientException('Bad Request', new GuzzleRequest('POST', 'https://oauth2.googleapis.com/token'), new Response(400)));

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...apiSignInAttempt('google')])
        ->assertStatus(422);
});
