<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use Illuminate\Http\Request;
use GuzzleHttp\Psr7\Response;
use Workbench\App\Models\User;
use GuzzleHttp\Handler\MockHandler;
use Laravel\Socialite\Facades\Socialite;
use Simtabi\Laranail\AuthKit\Support\AuthKit;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Services\ApiSignInAttempts;
use Simtabi\Laranail\AuthKit\Social\Actions\StatelessSocialCallback;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialCallbackInput;
use Simtabi\Laranail\AuthKit\Social\Contracts\StatelessSocialCallbackInterface;

/*
 * Login CSRF and code replay on the session-less API (RFC 9700 sections 2.1 and 4.7).
 *
 * The API client relays the provider's `code` itself, so nothing ties that code to the attempt the
 * client started unless the server records the attempt and the client proves it is the one that
 * started it. These drive Google's real Socialite driver, answering from a queue instead of the
 * network, so the state the provider would see and the PKCE pair it would check are the real ones.
 */

/**
 * Point a provider's real driver at a queue of canned responses and record what it sends.
 *
 * @param array<int, array<string, mixed>> $sent filled with every request the driver makes
 */
function bindingProvider(string $provider, array &$sent, int $signIns = 1): void
{
    config()->set("services.{$provider}", [
        'client_id'     => 'client-id',
        'client_secret' => TestCredentials::secret('client'),
        'redirect'      => "app.example://social/{$provider}",
    ]);

    $responses = [];
    for ($i = 0; $i < $signIns; $i++) {
        $responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => TestCredentials::secret('provider'), 'token_type' => 'Bearer'], JSON_THROW_ON_ERROR));
        $responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode(['sub' => 'google-1', 'name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'email_verified' => true], JSON_THROW_ON_ERROR));
    }

    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    Socialite::driver(SocialProvider::from($provider)->driver())->setHttpClient(new Client(['handler' => $stack]));
}

/** @return array{url: string, state: string, binding: string} */
function beginApiSignIn(string $provider = 'google'): array
{
    return test()->getJson("/api/auth/social/{$provider}/redirect")->assertOk()->json('data');
}

/** @return array<string, string> */
function urlQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

it('hands the client a state and a binding with the URL, and keeps the binding out of the URL', function (): void {
    $sent = [];
    bindingProvider('google', $sent);

    $response = $this->getJson('/api/auth/social/google/redirect')->assertOk();
    $attempt = $response->json('data');
    $query = urlQuery($attempt['url']);

    expect($attempt['state'])->toBeString()->not->toBeEmpty()
        ->and($attempt['binding'])->toBeString()->toHaveLength(64)
        ->and($query['state'])->toBe($attempt['state'])
        ->and($attempt['url'])->not->toContain($attempt['binding'])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($sent)->toBeEmpty();
});

it('signs in when the code comes back with its state and binding, proving PKCE on the exchange', function (): void {
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();
    $query = urlQuery($attempt['url']);

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']])
        ->assertHeader('Cache-Control', 'no-store, private');

    // The provider would refuse a verifier that does not hash to the challenge it was shown.
    parse_str((string) $sent[0]['request']->getBody(), $exchange);
    expect($query['code_challenge_method'])->toBe('S256')
        ->and($exchange['code'])->toBe('provider-code')
        ->and($exchange['code_verifier'])->toBeString()->not->toBeEmpty()
        ->and(rtrim(strtr(base64_encode(hash('sha256', $exchange['code_verifier'], true)), '+/', '-_'), '='))->toBe($query['code_challenge'])
        ->and($exchange)->not->toHaveKey('binding');
    $this->assertDatabaseHas('socials', ['provider' => 'google', 'provider_id' => 'google-1']);
});

it('refuses a callback missing its state or binding, before any exchange', function (string $missing): void {
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();
    $body = ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']];
    unset($body[$missing]);

    $this->postJson('/api/auth/social/google/callback', $body)->assertUnprocessable()->assertJsonValidationErrors($missing);

    expect($sent)->toBeEmpty()->and(User::query()->count())->toBe(0);
})->with(['state', 'binding']);

it('refuses a wrong binding without exchanging the code, and without spending the attempt', function (): void {
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => bin2hex(random_bytes(32))])
        ->assertUnprocessable()
        ->assertJsonPath('message', __('laranail/authkit-social-login::messages.sign_in_failed'));
    expect($sent)->toBeEmpty();

    // Anyone can read a state off a URL; a wrong guess must not cancel the real client's attempt.
    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']])->assertOk();
});

it("refuses an attacker's code delivered to the victim's client with the attacker's state", function (): void {
    $sent = [];
    bindingProvider('google', $sent);
    // The attacker starts an attempt of their own and completes it at the provider as themselves.
    $attacker = beginApiSignIn();
    $victim = beginApiSignIn();

    // The victim's client relays the code and state that arrived on its redirect, with its own binding.
    $this->postJson('/api/auth/social/google/callback', ['code' => 'attacker-code', 'state' => $attacker['state'], 'binding' => $victim['binding']])
        ->assertUnprocessable();

    expect($sent)->toBeEmpty()->and(Social::query()->count())->toBe(0);
});

it('refuses a replayed state', function (): void {
    $sent = [];
    bindingProvider('google', $sent, signIns: 2);
    $attempt = beginApiSignIn();
    $body = ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']];

    $this->postJson('/api/auth/social/google/callback', $body)->assertOk();
    $this->postJson('/api/auth/social/google/callback', $body)->assertUnprocessable();

    expect($sent)->toHaveCount(2);
});

it('refuses an expired state', function (): void {
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();

    $this->travel(601)->seconds();

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']])
        ->assertUnprocessable();
    expect($sent)->toBeEmpty();
});

it('caps a configured lifetime at ten minutes', function (): void {
    config()->set('laranail.authkit-social-login.api.binding.ttl', 3600);
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();

    $this->travel(601)->seconds();

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']])
        ->assertUnprocessable();
    expect($sent)->toBeEmpty();
});

it('refuses a state issued for one provider on another', function (): void {
    $google = [];
    $github = [];
    bindingProvider('google', $google);
    bindingProvider('github', $github);
    $attempt = beginApiSignIn('google');

    $this->postJson('/api/auth/social/github/callback', ['code' => 'provider-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']])
        ->assertUnprocessable();

    expect($github)->toBeEmpty()->and($google)->toBeEmpty();
});

it('refuses an attempt recorded for another guard', function (): void {
    $sent = [];
    bindingProvider('google', $sent);
    $state = bin2hex(random_bytes(20));
    $binding = app(ApiSignInAttempts::class)->issue(state: $state, provider: 'google', guard: 'admin', session: ['state' => $state], pkce: false);

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', 'state' => $state, 'binding' => $binding])
        ->assertUnprocessable();
    expect($sent)->toBeEmpty();
});

it('enforces the binding in the action, not only at the route', function (): void {
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();
    $input = new StatelessSocialCallbackInput(code: 'provider-code', state: $attempt['state'], binding: bin2hex(random_bytes(32)));

    expect(app(StatelessSocialCallbackInterface::class)->execute(SocialProvider::GOOGLE, AuthKit::guard(), $input))->toBeNull()
        ->and($sent)->toBeEmpty();
});

it('reads its input from its parameters, never from the framework request', function (): void {
    // Before 0.2 the action read `code`, `state` and `binding` from a Request in its constructor. The
    // framework request here carries the right binding and a different code; the explicit input is
    // what must decide, both ways round.
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();
    $this->app->instance('request', Request::create('/', 'POST', ['code' => 'request-code', 'state' => $attempt['state'], 'binding' => $attempt['binding']]));
    $callback = app(StatelessSocialCallbackInterface::class);

    $wrong = new StatelessSocialCallbackInput(code: 'input-code', state: $attempt['state'], binding: bin2hex(random_bytes(32)));
    expect($callback->execute(SocialProvider::GOOGLE, AuthKit::guard(), $wrong))->toBeNull()
        ->and($sent)->toBeEmpty();

    $this->app->instance('request', Request::create('/', 'POST', ['code' => 'request-code', 'binding' => 'not-it']));
    $right = new StatelessSocialCallbackInput(code: 'input-code', state: $attempt['state'], binding: $attempt['binding']);
    expect($callback->execute(SocialProvider::GOOGLE, AuthKit::guard(), $right))->not->toBeNull();

    // The code the provider was asked to redeem is the input's, and the binding never reached it.
    parse_str((string) $sent[0]['request']->getBody(), $exchange);
    expect($exchange['code'])->toBe('input-code')
        ->and($exchange)->not->toHaveKey('binding');
});

it('reads its input from its parameters with the binding off, too', function (): void {
    config()->set('laranail.authkit-social-login.api.binding.required', false);
    $sent = [];
    bindingProvider('google', $sent);
    $this->app->instance('request', Request::create('/', 'POST', ['code' => 'request-code']));

    expect(app(StatelessSocialCallbackInterface::class)->execute(SocialProvider::GOOGLE, AuthKit::guard(), new StatelessSocialCallbackInput(code: 'input-code')))->not->toBeNull();

    parse_str((string) $sent[0]['request']->getBody(), $exchange);
    expect($exchange['code'])->toBe('input-code');
});

it('hands the driver the provider\'s own fields beside the code and state, and never the binding', function (bool $bound): void {
    // Before 0.2 the driver read the live request, so whatever the provider sent back beside the code
    // reached it -- Apple's first-sign-in `user` name is the one that matters. It still does; the
    // binding, which proves the client started the attempt, is the one field it must never see.
    config()->set('laranail.authkit-social-login.api.binding.required', $bound);
    $seen = new ArrayObject;
    Socialite::extend('google', fn (): Laravel\Socialite\Two\GoogleProvider => new class(request(), 'client-id', TestCredentials::secret('client'), 'https://app.test/auth/social/google/callback', $seen) extends Laravel\Socialite\Two\GoogleProvider
    {
        public function __construct(Request $request, string $clientId, string $clientSecret, string $redirectUrl, private ArrayObject $seen)
        {
            parent::__construct($request, $clientId, $clientSecret, $redirectUrl);
        }

        public function user()
        {
            $this->seen->exchangeArray($this->request->all());

            throw new Laravel\Socialite\Two\InvalidStateException;
        }
    });
    $attempt = $bound ? apiSignInAttempt('google') : [];
    $user = json_encode(['name' => ['firstName' => 'Ada', 'lastName' => 'Lovelace']], JSON_THROW_ON_ERROR);

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...$attempt, 'user' => $user])->assertStatus(422);

    $expected = ['user' => $user, 'code' => 'provider-code', ...array_intersect_key($attempt, ['state' => true])];
    $received = $seen->getArrayCopy();
    ksort($expected);
    ksort($received);

    expect($received)->toBe($expected)->not->toHaveKey('binding');
})->with(['binding required' => true, 'binding off' => false]);

it('takes no framework request in its constructor', function (): void {
    // An action holding a request is callable from HTTP only, and an instance shared between requests
    // -- a singleton binding under Octane -- would answer the next request from the previous one.
    $parameters = (new ReflectionMethod(StatelessSocialCallback::class, '__construct'))->getParameters();

    expect($parameters)->not->toBeEmpty();

    foreach ($parameters as $parameter) {
        $type = (string) $parameter->getType();

        expect(is_a($type, Symfony\Component\HttpFoundation\Request::class, true))->toBeFalse("\${$parameter->getName()} is a {$type}");
    }
});

it('refuses a driver it cannot hand the code to, rather than letting it read its own request', function (): void {
    config()->set('laranail.authkit-social-login.api.binding.required', false);
    // A driver with no setRequest() would read the code from the request it was built with: an input
    // the action never sees.
    Socialite::extend('google', fn (): Laravel\Socialite\Contracts\Provider => new class implements Laravel\Socialite\Contracts\Provider
    {
        public function redirect()
        {
            return new Illuminate\Http\RedirectResponse('https://accounts.google.com/o/oauth2/auth');
        }

        public function user()
        {
            throw new LogicException('The exchange must not be reached.');
        }
    });

    expect(fn () => app(StatelessSocialCallbackInterface::class)->execute(SocialProvider::GOOGLE, AuthKit::guard(), new StatelessSocialCallbackInput(code: 'provider-code')))
        ->toThrow(LogicException::class, 'which has no setRequest()');
});

it('adds PKCE only for the providers listed for it', function (string $provider, bool $pkce): void {
    $sent = [];
    bindingProvider($provider, $sent);

    expect(urlQuery(beginApiSignIn($provider)['url']))->{$pkce ? 'toHaveKey' : 'not'}('code_challenge');
})->with([['google', true], ['github', true], ['facebook', false]]);

it('starts an X sign-in, whose PKCE Socialite always turns on', function (): void {
    // X's driver keeps its PKCE verifier in the session whatever it is told, so a session-less start
    // used to fail with "Session store not set on request" before a URL existed.
    $sent = [];
    bindingProvider('x', $sent);
    $attempt = beginApiSignIn('x');
    $query = urlQuery($attempt['url']);

    expect($query['state'])->toBe($attempt['state'])
        ->and($query['code_challenge_method'])->toBe('S256');
});

it('starts an Apple sign-in carrying the nonce its callback checks', function (): void {
    // Apple's driver refuses a stateless callback outright, for want of a nonce to check the identity
    // token against. The attempt's own session now carries one.
    $sent = [];
    bindingProvider('apple', $sent);

    expect(urlQuery(beginApiSignIn('apple')['url']))->toHaveKey('nonce');
});

it('turns the binding off with one setting, restoring the old exchange', function (): void {
    config()->set('laranail.authkit-social-login.api.binding.required', false);
    $sent = [];
    bindingProvider('google', $sent);

    $attempt = beginApiSignIn();
    expect($attempt)->toHaveKey('url')->not->toHaveKey('state')->not->toHaveKey('binding')
        ->and(urlQuery($attempt['url']))->not->toHaveKey('state');

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code'])->assertOk();
    expect($sent)->toHaveCount(2);
});

it('ships the binding on, with an attempt that lives ten minutes at most', function (): void {
    $shipped = require dirname(__DIR__, 2) . '/config/authkit-social-login.php';

    expect($shipped['api']['binding']['required'])->toBeTrue()
        ->and($shipped['api']['binding']['ttl'])->toBeLessThanOrEqual(600)
        ->and($shipped['api']['pkce'])->toBe(['google', 'github', 'x']);
});

it('asks the provider for the configured scopes and parameters on the API too', function (): void {
    $sent = [];
    bindingProvider('google', $sent);
    config()->set('laranail.authkit-social-login.google.scopes', ['openid', 'email', 'profile', 'https://www.googleapis.com/auth/calendar.readonly']);
    config()->set('laranail.authkit-social-login.google.with', ['hd' => 'example.com', 'prompt' => 'select_account']);

    $query = urlQuery(beginApiSignIn()['url']);

    expect($query['scope'])->toContain('calendar.readonly')
        ->and($query['hd'])->toBe('example.com')
        ->and($query['prompt'])->toBe('select_account');
});

it('applies provider options to the API redirect by provider slug rather than driver key', function (): void {
    config()->set('services.linkedin-openid', [
        'client_id'     => 'client-id',
        'client_secret' => TestCredentials::secret('client'),
        'redirect'      => 'app.example://social/linkedin',
    ]);
    config()->set('laranail.authkit-social-login.linkedin.scopes', ['openid', 'profile', 'email', 'w_member_social']);
    config()->set('laranail.authkit-social-login.linkedin.with', ['prompt' => 'consent']);

    $query = urlQuery(beginApiSignIn('linkedin')['url']);

    expect($query['scope'])->toContain('w_member_social')
        ->and($query['prompt'])->toBe('consent');
});

it('applies configured scopes and parameters before the API callback resolves the user', function (bool $bound): void {
    config()->set('laranail.authkit-social-login.api.binding.required', $bound);
    config()->set('laranail.authkit-social-login.google.scopes', ['openid', 'email', 'profile', 'https://www.googleapis.com/auth/calendar.readonly']);
    config()->set('laranail.authkit-social-login.google.with', ['hd' => 'example.com', 'prompt' => 'select_account']);
    $seen = new ArrayObject;
    Socialite::extend('google', fn (): Laravel\Socialite\Two\GoogleProvider => new class(request(), 'client-id', TestCredentials::secret('client'), 'https://app.test/auth/social/google/callback', $seen) extends Laravel\Socialite\Two\GoogleProvider
    {
        public function __construct(Request $request, string $clientId, string $clientSecret, string $redirectUrl, private ArrayObject $seen)
        {
            parent::__construct($request, $clientId, $clientSecret, $redirectUrl);
        }

        public function user()
        {
            $this->seen->exchangeArray(['scopes' => $this->getScopes(), 'parameters' => $this->parameters]);

            throw new Laravel\Socialite\Two\InvalidStateException;
        }
    });
    $attempt = $bound ? apiSignInAttempt('google') : [];

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...$attempt])->assertStatus(422);

    $seen = $seen->getArrayCopy();
    expect($seen['scopes'])->toContain('https://www.googleapis.com/auth/calendar.readonly')
        ->and($seen['parameters'])->toMatchArray(['hd' => 'example.com', 'prompt' => 'select_account']);
})->with(['binding required' => true, 'binding off' => false]);

it('keeps configured options when stateless() returns a fresh driver in both API legs', function (): void {
    config()->set('laranail.authkit-social-login.api.binding.required', false);
    config()->set('laranail.authkit-social-login.google.scopes', ['openid', 'email', 'profile', 'https://www.googleapis.com/auth/calendar.readonly']);
    config()->set('laranail.authkit-social-login.google.with', ['hd' => 'example.com']);
    $seen = new ArrayObject;
    Socialite::extend('google', fn (): Laravel\Socialite\Two\GoogleProvider => new class(request(), 'client-id', TestCredentials::secret('client'), 'https://app.test/auth/social/google/callback', $seen) extends Laravel\Socialite\Two\GoogleProvider
    {
        public function __construct(Request $request, string $clientId, string $clientSecret, string $redirectUrl, private ArrayObject $seen)
        {
            parent::__construct($request, $clientId, $clientSecret, $redirectUrl);
        }

        public function stateless()
        {
            $fresh = clone $this;
            $fresh->stateless = true;
            $fresh->scopes = [];
            $fresh->parameters = [];

            return $fresh;
        }

        public function user()
        {
            $this->seen->exchangeArray(['scopes' => $this->getScopes(), 'parameters' => $this->parameters]);

            throw new Laravel\Socialite\Two\InvalidStateException;
        }
    });

    $query = urlQuery(beginApiSignIn()['url']);
    expect($query['scope'])->toContain('https://www.googleapis.com/auth/calendar.readonly')
        ->and($query['hd'])->toBe('example.com');

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code'])->assertStatus(422);

    $seen = $seen->getArrayCopy();
    expect($seen['scopes'])->toContain('https://www.googleapis.com/auth/calendar.readonly')
        ->and($seen['parameters'])->toMatchArray(['hd' => 'example.com']);
});

it('leaves the driver Socialite shares untouched when it starts an API sign-in', function (): void {
    // The redirect leg works on a copy. Before 2026-12 it set scopes, PKCE and a session-bearing
    // request on the driver Socialite caches for the whole process, and had to put the request back.
    $sent = [];
    bindingProvider('google', $sent);
    config()->set('laranail.authkit-social-login.google.scopes', ['openid', 'email', 'profile', 'https://www.googleapis.com/auth/calendar.readonly']);

    $shared = app(Laravel\Socialite\Contracts\Factory::class)->driver('google');
    $scopesBefore = $shared->getScopes();

    expect(urlQuery(beginApiSignIn()['url'])['scope'])->toContain('calendar.readonly');

    expect(app(Laravel\Socialite\Contracts\Factory::class)->driver('google'))->toBe($shared)
        ->and($shared->getScopes())->toBe($scopesBefore)
        ->and($shared->getScopes())->not->toContain('https://www.googleapis.com/auth/calendar.readonly');
});

it('leaves the driver Socialite shares untouched when it finishes an API sign-in', function (bool $bound): void {
    // The callback leg works on a copy, as the redirect leg does. Before 0.2 it set the attempt's
    // request, session and PKCE on the driver Socialite caches for the whole process, and put the
    // framework request back afterwards; with the binding off it made that driver stateless for good.
    config()->set('laranail.authkit-social-login.api.binding.required', $bound);
    $sent = [];
    bindingProvider('google', $sent);
    $attempt = beginApiSignIn();

    $shared = app(Laravel\Socialite\Contracts\Factory::class)->driver('google');
    $read = fn (string $property): mixed => (fn () => $this->{$property})->call($shared);
    $before = ['request' => $read('request'), 'stateless' => $read('stateless'), 'usesPKCE' => $read('usesPKCE')];

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...array_intersect_key($attempt, ['state' => 1, 'binding' => 1])])->assertOk();

    expect(app(Laravel\Socialite\Contracts\Factory::class)->driver('google'))->toBe($shared)
        ->and($read('request'))->toBe($before['request'])
        ->and($read('stateless'))->toBe($before['stateless'])->toBeFalse()
        ->and($read('usesPKCE'))->toBe($before['usesPKCE']);
})->with(['binding required' => true, 'binding off' => false]);

it('leaves no attempt session or code on a driver whose copies share their provider', function (bool $bound): void {
    // Each leg clones the driver Socialite caches, and a clone is shallow. A driver that keeps its
    // request in an object the clone shares -- here a decorator around the real Google provider --
    // would otherwise keep the last attempt's session (state, PKCE verifier) and code on that shared
    // provider, for the next request in the same worker. Each leg detaches it in a finally.
    config()->set('laranail.authkit-social-login.api.binding.required', $bound);
    $sent = [];
    bindingProvider('google', $sent);
    $inner = Socialite::driver('google');
    Socialite::forgetDrivers();
    Socialite::extend('google', fn (): object => new class($inner)
    {
        public function __construct(public object $provider) {}

        /** @param array<mixed> $arguments */
        public function __call(string $method, array $arguments): mixed
        {
            $result = $this->provider->{$method}(...$arguments);

            return $result === $this->provider ? $this : $result;
        }

        public function setRequest(Request $request): static
        {
            $this->provider->setRequest($request);

            return $this;
        }

        public function stateless(): static
        {
            $this->provider->stateless();

            return $this;
        }

        public function redirect(): mixed
        {
            return $this->provider->redirect();
        }

        public function user(): mixed
        {
            return $this->provider->user();
        }
    });
    $request = fn (): Request => (fn () => $this->request)->call($inner);

    $attempt = beginApiSignIn();

    expect($request()->hasSession())->toBeFalse();

    $this->postJson('/api/auth/social/google/callback', ['code' => 'provider-code', ...array_intersect_key($attempt, ['state' => 1, 'binding' => 1])])->assertOk();

    expect($sent)->toHaveCount(2)
        ->and($request()->hasSession())->toBeFalse()
        ->and($request()->all())->toBe([]);
})->with(['binding required' => true, 'binding off' => false]);
