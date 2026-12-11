<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use Illuminate\Http\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Session\Store;
use Workbench\App\Models\User;
use GuzzleHttp\Handler\MockHandler;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Session\ArraySessionHandler;
use Laravel\Socialite\Two\SlackOpenIdProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\AuthKit\Social\Support\ExternalIdentity;
use Simtabi\Laranail\AuthKit\Social\Services\GitLabSocialProvider;
use Simtabi\Laranail\AuthKit\Social\Services\BitbucketSocialProvider;
use Simtabi\Laranail\AuthKit\Social\Services\MicrosoftSocialProvider;
use Simtabi\Laranail\AuthKit\Social\Contracts\CreateSocialAccountActionInterface;

// GitLab, Bitbucket and Slack link and provision only on an address their provider confirmed.
// Microsoft, like Facebook, never does: its own documentation says its `email` claim is mutable.

function workResponse(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

/**
 * A real driver, built through Socialite and the package's registration, answering from $responses.
 *
 * @param array<int, Response> $responses
 * @param array<int, mixed> $history filled with the requests the driver sent
 * @param array<string, mixed> $settings extra provider settings, such as `host` or `tenant`
 */
function workDriver(string $driver, array $responses, array &$history = [], array $settings = [], bool $stateless = true)
{
    config()->set("services.{$driver}", [
        'client_id'     => 'client-id',
        'client_secret' => TestCredentials::secret('client'),
        'redirect'      => "https://app.test/auth/social/{$driver}/callback",
        ...$settings,
    ]);

    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    $instance = Socialite::driver($driver);
    $instance->setHttpClient(new Client(['handler' => $stack]));
    $request = Request::create('/callback', 'GET', ['code' => 'authorization-code', 'state' => 'valid-state']);
    $session = new Store('provider_test', new ArraySessionHandler(120));
    $session->put('state', 'valid-state');
    $request->setLaravelSession($session);
    $instance->setRequest($request);

    if ($stateless) {
        $instance->stateless();
    }

    return $instance;
}

function gitLabProfile(?string $confirmedAt = '2026-01-04T09:05:22Z'): array
{
    return ['id' => 4321, 'username' => 'ama', 'name' => 'Ama Owusu', 'email' => 'ama@example.com', 'avatar_url' => null, 'confirmed_at' => $confirmedAt];
}

it('resolves each new provider to the driver that reads its verification', function (string $driver, string $class): void {
    config()->set("services.{$driver}", ['client_id' => 'client-id', 'client_secret' => TestCredentials::secret('client'), 'redirect' => 'https://app.test/callback']);

    expect(Socialite::driver($driver))->toBeInstanceOf($class);
})->with([
    ['gitlab', GitLabSocialProvider::class],
    ['bitbucket', BitbucketSocialProvider::class],
    ['slack-openid', SlackOpenIdProvider::class],
    ['microsoft', MicrosoftSocialProvider::class],
]);

it('maps each slug to its driver and publishes the credentials there', function (): void {
    expect(SocialProvider::SLACK->driver())->toBe('slack-openid')
        ->and(SocialProvider::GITLAB->driver())->toBe('gitlab')
        ->and(SocialProvider::BITBUCKET->driver())->toBe('bitbucket')
        ->and(SocialProvider::MICROSOFT->driver())->toBe('microsoft');

    $config = require dirname(__DIR__, 2) . '/config/authkit-social-login.php';

    foreach (['gitlab', 'bitbucket', 'slack', 'microsoft'] as $slug) {
        expect(array_keys($config[$slug]))->toContain('client_id', 'client_secret', 'redirect', 'scopes')
            ->and(config('services.' . SocialProvider::from($slug)->driver()))->toBe($config[$slug]);
    }
});

it('reads the GitLab user from API v4 with the token in a header, and trusts a confirmed address', function (): void {
    $history = [];
    $token = TestCredentials::secret('provider');
    $user = workDriver('gitlab', [workResponse(gitLabProfile())], $history)->userFromToken($token);

    $request = $history[0]['request'];

    expect((string) $request->getUri())->toBe('https://gitlab.com/api/v4/user')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer ' . $token)
        ->and($user->getId())->toBe(4321)
        ->and($user->getEmail())->toBe('ama@example.com')
        ->and(SocialProvider::GITLAB->hasVerifiedEmail($user->getRaw()))->toBeTrue();
});

it('does not trust a GitLab address that was never confirmed', function (?string $confirmedAt): void {
    $user = workDriver('gitlab', [workResponse(gitLabProfile($confirmedAt))])->userFromToken(TestCredentials::secret('provider'));

    expect(SocialProvider::GITLAB->hasVerifiedEmail($user->getRaw()))->toBeFalse();
})->with(['no confirmation' => [null], 'empty' => ['']]);

it('ignores an email_verified the GitLab payload itself carries', function (): void {
    $user = workDriver('gitlab', [workResponse([...gitLabProfile(null), 'email_verified' => true])])->userFromToken(TestCredentials::secret('provider'));

    expect(SocialProvider::GITLAB->hasVerifiedEmail($user->getRaw()))->toBeFalse();
});

it('reaches a self-managed GitLab through the configured host', function (): void {
    $history = [];
    $driver = workDriver('gitlab', [workResponse(gitLabProfile())], $history, ['host' => 'https://git.example.test/']);

    expect($driver->redirect()->getTargetUrl())->toStartWith('https://git.example.test/oauth/authorize?');

    $driver->userFromToken(TestCredentials::secret('provider'));

    expect((string) $history[0]['request']->getUri())->toBe('https://git.example.test/api/v4/user');
});

it('uses Bitbuckets confirmed primary address and nothing else', function (): void {
    $user = workDriver('bitbucket', [
        workResponse(['uuid' => '{b1}', 'username' => 'ama', 'display_name' => 'Ama Owusu']),
        workResponse(['values' => [
            ['type' => 'email', 'email' => 'other@example.com', 'is_primary' => false, 'is_confirmed' => true],
            ['type' => 'email', 'email' => 'ama@example.com', 'is_primary' => true, 'is_confirmed' => true],
        ]]),
    ])->userFromToken(TestCredentials::secret('provider'));

    expect($user->getEmail())->toBe('ama@example.com')
        ->and(SocialProvider::BITBUCKET->hasVerifiedEmail($user->getRaw()))->toBeTrue();
});

it('does not trust Bitbucket without a confirmed primary address', function (array $emails, int $status): void {
    $user = workDriver('bitbucket', [
        workResponse(['uuid' => '{b1}', 'username' => 'ama', 'display_name' => 'Ama Owusu']),
        workResponse($emails, $status),
    ])->userFromToken(TestCredentials::secret('provider'));

    expect($user->getEmail())->toBeNull()
        ->and(SocialProvider::BITBUCKET->hasVerifiedEmail($user->getRaw()))->toBeFalse();
})->with([
    'unconfirmed primary' => [['values' => [['type' => 'email', 'email' => 'ama@example.com', 'is_primary' => true, 'is_confirmed' => false]]], 200],
    'permission denied'   => [[], 403],
]);

it('does not mark a Bitbucket address verified when the email scope is removed', function (): void {
    $user = workDriver('bitbucket', [workResponse(['uuid' => '{b1}', 'username' => 'ama', 'email' => 'ama@example.com'])])
        ->setScopes(['account'])
        ->userFromToken(TestCredentials::secret('provider'));

    expect(SocialProvider::BITBUCKET->hasVerifiedEmail($user->getRaw()))->toBeFalse();
});

it('reads Slacks own email_verified claim', function (mixed $claim, bool $verified): void {
    $user = workDriver('slack-openid', [workResponse(['ok' => true, 'sub' => 'U0R7JM', 'email' => 'ama@example.com', 'email_verified' => $claim, 'name' => 'Ama'])])
        ->userFromToken(TestCredentials::secret('provider'));

    expect($user->getId())->toBe('U0R7JM')
        ->and(SocialProvider::SLACK->hasVerifiedEmail($user->getRaw()))->toBe($verified);
})->with([[true, true], [false, false], [null, false]]);

it('sends Microsoft sign-ins to the configured tenant and identifies them by sub', function (): void {
    $history = [];
    $driver = workDriver('microsoft', [workResponse(['sub' => 'AAAAAAAAAAAAAAAAAAAAAIkzqFVrSaSaFHy782bbtaQ', 'name' => 'Ama Owusu', 'email' => 'ama@contoso.example'])], $history, ['tenant' => 'contoso.example']);

    $location = $driver->redirect()->getTargetUrl();
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://login.microsoftonline.com/contoso.example/oauth2/v2.0/authorize?')
        ->and($query['scope'])->toBe('openid profile email');

    $user = $driver->userFromToken(TestCredentials::secret('provider'));

    expect((string) $history[0]['request']->getUri())->toBe('https://graph.microsoft.com/oidc/userinfo')
        ->and($user->getId())->toBe('AAAAAAAAAAAAAAAAAAAAAIkzqFVrSaSaFHy782bbtaQ')
        ->and($user->getEmail())->toBe('ama@contoso.example');
});

it('defaults Microsoft to the common tenant', function (): void {
    expect(workDriver('microsoft', [])->redirect()->getTargetUrl())
        ->toStartWith('https://login.microsoftonline.com/common/oauth2/v2.0/authorize?');
});

it('never links or provisions by a Microsoft address, whatever the payload claims', function (): void {
    expect(SocialProvider::MICROSOFT->assertsEmailVerified())->toBeFalse()
        ->and(SocialProvider::MICROSOFT->hasVerifiedEmail(['email_verified' => true, 'xms_edov' => true]))->toBeFalse();

    User::factory()->create(['email' => 'ama@example.com']);
    $raw = ['id' => 'ms-1', 'sub' => 'ms-1', 'email' => 'ama@example.com', 'name' => 'Ama', 'email_verified' => true];
    $identity = (new SocialiteUser)->setRaw($raw)->map($raw);
    $identity->token = TestCredentials::secret('provider');
    Socialite::fake('microsoft', $identity);

    $this->get('/auth/social/microsoft/callback')->assertRedirect('/login')->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(Social::query()->count())->toBe(0)->and(User::query()->count())->toBe(1);
});

it('signs a linked Microsoft identity in through the real driver', function (): void {
    $user = User::factory()->create();
    $raw = ['id' => 'ms-1', 'email' => null, 'name' => 'Ama'];
    app(CreateSocialAccountActionInterface::class)->execute($user, SocialProvider::MICROSOFT, ExternalIdentity::fromSocialite((new SocialiteUser)->setRaw($raw)->map($raw)));

    $driver = workDriver('microsoft', [
        workResponse(['access_token' => TestCredentials::secret('provider')]),
        workResponse(['sub' => 'ms-1', 'name' => 'Ama', 'email' => 'someone-else@example.com']),
    ], stateless: false);
    Socialite::shouldReceive('driver')->with('microsoft')->andReturn($driver);

    $this->get('/auth/social/microsoft/callback?code=authorization-code&state=valid-state')->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
});

it('links a GitLab sign-in to the account holding the confirmed address', function (): void {
    $existing = User::factory()->create(['email' => 'ama@example.com']);
    $driver = workDriver('gitlab', [
        workResponse(['access_token' => TestCredentials::secret('provider')]),
        workResponse(gitLabProfile()),
    ], stateless: false);
    Socialite::shouldReceive('driver')->with('gitlab')->andReturn($driver);

    $this->get('/auth/social/gitlab/callback?code=authorization-code&state=valid-state')->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($existing);
    $this->assertDatabaseHas('socials', ['provider' => 'gitlab', 'provider_id' => '4321', 'socialable_id' => $existing->id]);
});
