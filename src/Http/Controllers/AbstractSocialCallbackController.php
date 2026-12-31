<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Http\Controllers;

use LogicException;
use Illuminate\Http\Request;
use Simtabi\Laranail\AuthKit\Support\AuthKit;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Enums\AuthStatus;
use Simtabi\Laranail\AuthKit\Support\AuthResult;
use Simtabi\Laranail\AuthKit\Contracts\LoginUserInterface;
use Simtabi\Laranail\AuthKit\Contracts\AccountStatusInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Simtabi\Laranail\AuthKit\Http\Controllers\AbstractAuthController;
use Simtabi\Laranail\AuthKit\Contracts\TwoFactorAuthenticationInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\SocialCallbackActionInterface;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SocialProviderUnavailableException;

abstract class AbstractSocialCallbackController extends AbstractAuthController
{
    public function __invoke(
        Request $request,
        SocialCallbackActionInterface $socialAction,
        LoginUserInterface $loginAction,
        TwoFactorAuthenticationInterface $twoFactor,
    ): mixed {
        try {
            $result = $socialAction->execute(
                request: $request,
                guard: $this->guard(),
            );
        } catch (SocialProviderUnavailableException $exception) {
            report($exception);

            return $this->unavailable(request: $request, exception: $exception);
        }

        if ($request->expectsJson()) {
            // A disabled account is told nothing about itself: the same answer as any refusal.
            if ($result->status === AuthStatus::Passed && $result->user !== null && ! $this->maySignIn($result->user)) {
                return $this->jsonResponse(status: 'failed', data: ['message' => __('laranail/authkit-social-login::messages.authentication_failed')], code: 422);
            }

            // Asked here too: this answer signs nobody in, but it must not hand out the account's
            // details on the first factor alone.
            if ($result->status === AuthStatus::Passed && $result->user !== null && $twoFactor->enabled($result->user)) {
                return $this->jsonResponse(status: 'mfa_required', data: ['message' => __('laranail/authkit-social-login::messages.second_factor_required')], code: 202);
            }

            return match ($result->status) {
                AuthStatus::Passed => $this->jsonResponse(status: 'passed', data: ['user' => $result->user === null ? null : $this->presentUser($result->user)]),
                AuthStatus::Failed => $this->jsonResponse(status: 'failed', data: ['message' => __('laranail/authkit-social-login::messages.authentication_failed')], code: 422),
                default            => $this->jsonResponse(status: 'failed', data: ['message' => __('laranail/authkit-social-login::messages.authentication_failed')], code: 422),
            };
        }

        // Before `handlePassed()`, so a subclass overriding that cannot sign in past it. The provider
        // is a first factor, as a password is; an account with a second factor enrolled is not
        // signed in until it is answered. Enrolment is the authority, never a config flag.
        if ($result->status === AuthStatus::Passed && $result->user !== null && $twoFactor->enabled($result->user)) {
            return $this->secondFactorOwed(request: $request, result: $result);
        }

        return match ($result->status) {
            AuthStatus::Passed => $this->handlePassed(request: $request, result: $result, loginAction: $loginAction),
            AuthStatus::Failed => $this->failed(request: $request, result: $result),
            default            => $this->failed(request: $request, result: $result),
        };
    }

    protected function handlePassed(Request $request, AuthResult $result, LoginUserInterface $loginAction): mixed
    {
        // A passed result always carries its user: AuthResult::passed() is the only constructor
        // that sets the Passed status, and it requires one. The property is nullable only because
        // the failed and throttled results share the class. Stated here so a result built any other
        // way fails naming the cause, instead of as a TypeError inside the login action.
        if ($result->user === null) {
            throw new LogicException(
                'laranail/authkit-social-login was asked to sign in a passed social result that carries no user.',
            );
        }

        $loginAction->execute(
            user: $result->user,
            guard: $this->guard(),
        );

        return $this->passed(request: $request, result: $result);
    }

    /** Resolved here, not injected, so a subclass overriding `__invoke()` keeps its signature. */
    protected function maySignIn(Authenticatable $user): bool
    {
        // @facade-call-exempt: Controller framework bridge; injecting it would change the overridable `__invoke()`.
        return app(AccountStatusInterface::class)->canSignIn($user);
    }

    protected function passed(Request $request, AuthResult $result): mixed
    {
        return redirect()->intended(default: AuthKit::afterLoginRedirect());
    }

    /** The provider could not be reached: a 503, and an invitation to try again, not a refusal. */
    protected function unavailable(Request $request, SocialProviderUnavailableException $exception): mixed
    {
        $message = __('laranail/authkit-social-login::messages.provider_unavailable');

        if ($request->expectsJson()) {
            return $this->jsonResponse(status: 'unavailable', data: ['message' => $message], code: 503);
        }

        return redirect()->to(path: route('login'))->withErrors(provider: ['email' => $message]);
    }

    /**
     * Hand a sign-in that still owes its second factor to the browser challenge page.
     *
     * The page is authkit-preset's: this stores the pending sign-in under the key the preset's own
     * password login uses, `AuthKit::TWO_FACTOR_PENDING`, and redirects there. Without the preset
     * there is no browser challenge to send the user to, so the sign-in is refused rather than
     * completed on the provider alone.
     */
    protected function secondFactorOwed(Request $request, AuthResult $result): mixed
    {
        try {
            $challenge = route('two-factor.challenge');
        } catch (RouteNotFoundException) {
            return redirect()->to(path: route('login'))
                ->withErrors(provider: ['email' => __('laranail/authkit-social-login::messages.second_factor_required')]);
        }

        $user = $result->authenticated();

        $request->session()->put(AuthKit::TWO_FACTOR_PENDING, [
            'user_id'  => $user->getAuthIdentifier(),
            'guard'    => $this->guard(),
            'remember' => false,
        ]);
        $request->session()->regenerate();

        return redirect()->to(path: $challenge);
    }

    protected function failed(Request $request, AuthResult $result): mixed
    {
        return redirect()->to(path: route('login'))
            ->withErrors(provider: ['email' => __('laranail/authkit-social-login::messages.authentication_failed')]);
    }
}
