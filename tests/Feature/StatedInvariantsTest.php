<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Store;
use Workbench\App\Models\User;
use Laravel\Socialite\Contracts\Provider;
use Illuminate\Session\ArraySessionHandler;
use Simtabi\Laranail\AuthKit\Support\AuthResult;
use Simtabi\Laranail\AuthKit\Contracts\LoginUserInterface;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Simtabi\Laranail\AuthKit\Social\Actions\ConnectSocialAccount;
use Simtabi\Laranail\AuthKit\Social\Services\SocialAccountService;
use Simtabi\Laranail\AuthKit\Social\Http\Controllers\SocialAccountsController;
use Simtabi\Laranail\AuthKit\Social\Http\Controllers\WebSocialCallbackController;

/*
 * Each of these states something static analysis needed said out loud, and that the code already
 * relied on. The refusals exist so that the one way each can break -- a misconfiguration, never a
 * user's input -- fails naming its cause rather than as a TypeError somewhere further in.
 */

it('refuses to resolve a missing user, naming the route, instead of failing inside an action', function (): void {
    // The accounts routes sit behind authentication middleware; a request reaching the controller
    // without a user means a route was registered without it.
    $request = Request::create('/user/social-accounts');

    expect(fn () => app(SocialAccountsController::class)->index($request, app(SocialAccountService::class)))
        ->toThrow(LogicException::class, 'expected an authenticated user on [user/social-accounts]');
});

it('refuses to sign in a passed result that carries no user', function (): void {
    // AuthResult::passed() always sets one; the property is public, so this is the one way to get a
    // passed result without it.
    $result = AuthResult::passed(User::factory()->create());
    $result->user = null;

    $login = Mockery::mock(LoginUserInterface::class);
    $login->shouldNotReceive('execute');

    $controller = app(WebSocialCallbackController::class);
    $handlePassed = fn () => $this->handlePassed(Request::create('/'), $result, $login);

    expect(fn () => $handlePassed->call($controller))
        ->toThrow(LogicException::class, 'passed social result that carries no user');
});

it('refuses a driver whose redirectUrl() stops returning a Socialite provider', function (): void {
    $driver = new class implements Provider
    {
        public function redirect()
        {
            throw new RuntimeException('The guard must refuse before the redirect is built.');
        }

        public function user()
        {
            throw new RuntimeException('The guard must refuse before the user is read.');
        }

        public function redirectUrl(string $url): string
        {
            return $url;
        }
    };

    $socialite = Mockery::mock(SocialiteFactory::class);
    $socialite->shouldReceive('driver')->andReturn($driver);
    app()->instance(SocialiteFactory::class, $socialite);

    $session = new Store('authkit_invariants_test', new ArraySessionHandler(120), Str::random(40));
    $session->start();
    $session->put('auth.password_confirmed_at', time());

    $request = Request::create('/auth/social/google/connect', 'POST');
    $request->setRouteResolver(fn () => (new Route('POST', '/auth/social/{provider}/connect', []))->bind($request));
    $request->route()->setParameter('provider', 'google');
    $request->setLaravelSession($session);

    expect(fn () => app(ConnectSocialAccount::class)->start($request, User::factory()->create(), 'web', 'https://app.test/callback'))
        ->toThrow(LogicException::class, 'expected the [google] Socialite driver to remain a Laravel\Socialite\Contracts\Provider after redirectUrl(); it returned string');
});
