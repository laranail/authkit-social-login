<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\AuthKit\Social\Support\SocialConfig;
use Simtabi\Laranail\AuthKit\Social\Support\SocialWebRoutes;
use Simtabi\Laranail\AuthKit\Contracts\AccountLockoutInterface;
use Simtabi\Laranail\AuthKit\Contracts\ChosenPasswordsInterface;
use Simtabi\Laranail\AuthKit\Contracts\PasswordNormalizerInterface;

/**
 * Asks for a recent password before a sign-in method is removed, by the rule connecting one uses: a
 * session confirmed within `auth.password_timeout`, or the password in the request body.
 *
 * An account recorded as never having chosen a password, as a provider-created one is, has none to
 * type and is not asked. One with nothing recorded, such as a migrated account, is asked, since it
 * may well have chosen its password; `unlink.confirm_unrecorded_password` set to `false` asks only
 * an account recorded as having chosen one.
 */
final readonly class ConfirmPasswordBeforeUnlink
{
    private const string SESSION_KEY = 'auth.password_confirmed_at';

    public function __construct(
        private ChosenPasswordsInterface $chosenPasswords,
        private AccountLockoutInterface $lockout,
        private PasswordNormalizerInterface $passwords,
        private Factory $auth,
        private Repository $config,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable || ! $this->required($request, $user) || $this->passwordMatches($request, $user)) {
            return $next($request);
        }

        $message = __('laranail/authkit-social-login::messages.password_confirmation_required');

        if ($request->expectsJson()) {
            return new JsonResponse(['status' => 'failed', 'data' => ['reason' => 'password_confirmation_required', 'message' => $message]], 423);
        }

        return redirect()->back()->withErrors(['provider' => $message]);
    }

    /** Whether this request still owes a password. */
    public function required(Request $request, Authenticatable $user): bool
    {
        $chosen = $this->chosenPasswords->chosen($user);

        // No hash means nothing to type, whatever is or is not recorded.
        if ($chosen === false
            || (string) $user->getAuthPassword() === ''
            || ($chosen === null && ! (bool) SocialConfig::get('unlink.confirm_unrecorded_password', true))) {
            return false;
        }

        $confirmedAt = $request->hasSession() ? (int) $request->session()->get(self::SESSION_KEY, 0) : 0;

        return $confirmedAt <= 0 || (time() - $confirmedAt) >= (int) $this->config->get('auth.password_timeout', 10800);
    }

    /** The password from the body only, never the query string; a wrong one counts toward lockout. */
    private function passwordMatches(Request $request, Authenticatable $user): bool
    {
        $source = $request->isJson() ? $request->json() : $request->request;
        $password = $source->all()['password'] ?? '';

        if (! is_string($password) || $password === '') {
            return false;
        }

        $guard = (string) SocialWebRoutes::currentMount()['guard'];
        $this->lockout->assertUnlocked($user, $guard);

        if ($this->passwords->acceptedForm($this->auth->guard($guard)->getProvider(), $user, ['password' => $password]) === null) {
            $retryAfter = $this->lockout->recordFailure($user, $guard);

            if ($retryAfter > 0) {
                throw $this->lockout->lockedException($retryAfter);
            }

            return false;
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, time());
        }

        return true;
    }
}
