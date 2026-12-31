<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use Illuminate\Http\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Routing\Route;
use Workbench\App\Models\User;
use GuzzleHttp\Handler\MockHandler;
use Laravel\Socialite\Facades\Socialite;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Contracts\SocialCallbackActionInterface;

// The browser flows send PKCE (S256), so an authorization code taken from a redirect is useless
// without the verifier held in the browser's own session.

beforeEach(function (): void {
    config()->set('services.google', [
        'client_id'     => 'client-id',
        'client_secret' => TestCredentials::secret('client'),
        'redirect'      => 'https://app.test/auth/social/google/callback',
    ]);
});

/** @return array<string, string> */
function authorizationQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

it('asks for PKCE on the sign-in redirect', function (): void {
    $response = $this->get('/auth/social/google')->assertRedirect();

    expect(authorizationQuery((string) $response->headers->get('Location')))->toHaveKeys(['code_challenge', 'code_challenge_method']);
    $response->assertSessionHas('code_verifier');
});

it('asks for PKCE when connecting a provider', function (): void {
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);

    $response = $this->post('/auth/social/google/connect')->assertRedirect();

    expect(authorizationQuery((string) $response->headers->get('Location')))->toHaveKey('code_challenge');
});

it('sends the verifier on the token exchange of the callback', function (): void {
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([new Response(400, [], '{"error":"invalid_grant"}')]));
    $stack->push(Middleware::history($sent));

    $request = Request::create('/auth/social/google/callback', 'GET', ['code' => 'provider-code', 'state' => 'the-state']);
    $request->setRouteResolver(fn () => (new Route('GET', '/auth/social/{provider}/callback', []))->bind($request));
    $request->route()->setParameter('provider', 'google');
    $request->setLaravelSession(app('session.store'));
    $request->session()->put(['state' => 'the-state', 'code_verifier' => 'held-in-the-session']);

    Socialite::driver('google')->setRequest($request)->setHttpClient(new Client(['handler' => $stack]));

    app(SocialCallbackActionInterface::class)->execute($request, 'web');

    expect((string) ($sent[0]['request'] ?? null)?->getBody())->toContain('code_verifier=held-in-the-session');
});

it('leaves PKCE off a provider that is not listed', function (): void {
    config()->set('laranail.authkit-social-login.web.pkce', []);

    $response = $this->get('/auth/social/google')->assertRedirect();

    expect(authorizationQuery((string) $response->headers->get('Location')))->not->toHaveKey('code_challenge');
});
