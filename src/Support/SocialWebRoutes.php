<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

use Illuminate\Support\Facades\Route;
use Simtabi\Laranail\AuthKit\Support\AuthKit;

final class SocialWebRoutes
{
    /** Named limiter registered by the service provider for starting a deliberate connect. */
    public const string CONNECT_THROTTLE = 'laranail-social-connect';

    /** Named limiter shared by the browser sign-in redirect and callback, per address. */
    public const string SIGN_IN_THROTTLE = 'laranail-social-sign-in';

    /** @return array{guard: string, prefix: string, name: string, primary?: bool} */
    public static function currentMount(): array
    {
        $preset = '\\Simtabi\\Laranail\\AuthKit\\Preset\\Support\\AuthPreset';
        // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
        $route = request()->route();
        $currentName = $route?->getName();
        $currentUri = is_object($route) && method_exists($route, 'uri') ? $route->uri() : '';

        if (self::presetAvailable($preset)) {
            $bestMount = null;
            $bestScore = -1;

            foreach ($preset::mounts() as $mount) {
                $prefix = trim($mount['prefix'], '/');
                $nameMatches = is_string($currentName) && str_starts_with($currentName, $mount['name']);
                $uriMatches = $prefix === '' || $currentUri === $prefix || str_starts_with($currentUri, $prefix . '/');

                if ($nameMatches && $uriMatches) {
                    $score = strlen($mount['name']) + strlen($prefix);

                    if ($score > $bestScore) {
                        $bestMount = $mount;
                        $bestScore = $score;
                    }
                }
            }

            if ($bestMount !== null) {
                return $bestMount;
            }
        }

        return [
            'guard'   => SocialConfig::get('web.guard', 'web'),
            'prefix'  => SocialConfig::get('web.prefix', 'auth'),
            'name'    => SocialConfig::get('web.route_name_prefix', 'laranail-social.'),
            'primary' => true,
        ];
    }

    public static function register(): void
    {
        if (! SocialConfig::get('enabled', true)
            || ! AuthKit::socialLoginEnabled()) {
            return;
        }

        $preset = '\\Simtabi\\Laranail\\AuthKit\\Preset\\Support\\AuthPreset';
        $hasPreset = self::presetAvailable($preset);
        $mounts = $hasPreset
            ? $preset::mounts()
            : [[
                'guard'   => SocialConfig::get('web.guard', 'web'),
                'prefix'  => SocialConfig::get('web.prefix', 'auth'),
                'name'    => SocialConfig::get('web.route_name_prefix', 'laranail-social.'),
                'primary' => true,
            ]];
        $middleware = $hasPreset
            ? $preset::webMiddleware()
            : SocialConfig::get('web.middleware', ['web']);

        foreach ($mounts as $mount) {
            self::registerMount($mount, $middleware, $preset);
        }
    }

    public static function afterLoginRedirect(): string
    {
        $preset = '\\Simtabi\\Laranail\\AuthKit\\Preset\\Support\\AuthPreset';

        if (self::presetAvailable($preset)) {
            return $preset::afterLoginRedirect();
        }

        return (string) SocialConfig::get('web.after_login', '/dashboard');
    }

    /** @param array{guard: string, prefix: string, name: string, primary?: bool} $mount
     * @param array<int, string> $middleware
     */
    private static function registerMount(array $mount, array $middleware, string $preset): void
    {
        $guard = $mount['guard'];
        $prefix = trim($mount['prefix'], '/');
        $name = $mount['name'];
        $csrfMiddleware = self::presetAvailable($preset)
            ? $preset::csrfMiddleware()
            : self::csrfMiddleware();

        // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
        Route::name($name)->group(function () use ($guard, $prefix, $middleware, $csrfMiddleware): void {
            // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
            Route::prefix($prefix)->middleware([...$middleware, 'throttle:' . self::SIGN_IN_THROTTLE, 'guest:' . $guard])->group(function () use ($csrfMiddleware): void {
                // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
                Route::get('/social/{provider}', \Simtabi\Laranail\AuthKit\Social\Http\Controllers\WebSocialRedirectController::class)
                    ->name('social.redirect');

                // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
                Route::match(['GET', 'POST'], '/social/{provider}/callback', \Simtabi\Laranail\AuthKit\Social\Http\Controllers\WebSocialCallbackController::class)
                    ->withoutMiddleware($csrfMiddleware)
                    ->name('social.callback');
            });

            // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
            Route::prefix($prefix)->middleware([...$middleware, 'auth:' . $guard])->group(function () use ($csrfMiddleware): void {
                // Connecting is declared by reaching these endpoints, which sit behind `auth`,
                // rather than inferred from being signed in while reaching the guest sign-in pair.
                // A state-changing start is POST-only, CSRF-protected and strictly throttled: a GET
                // would let the recent-auth password land in URLs, logs and browser history.
                // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
                Route::post('/social/{provider}/connect', [\Simtabi\Laranail\AuthKit\Social\Http\Controllers\WebSocialConnectController::class, 'start'])
                    ->middleware([
                        'throttle:' . self::CONNECT_THROTTLE,
                        \Simtabi\Laranail\AuthKit\Social\Http\Middleware\VerifyCsrfWhenSessionExists::class . ':' . $csrfMiddleware,
                    ])
                    ->name('social.connect');

                // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
                Route::match(['GET', 'POST'], '/social/{provider}/connect/callback', [\Simtabi\Laranail\AuthKit\Social\Http\Controllers\WebSocialConnectController::class, 'callback'])
                    ->withoutMiddleware($csrfMiddleware)
                    ->name('social.connect.callback');

                // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
                Route::get('/user/social-accounts', [\Simtabi\Laranail\AuthKit\Social\Http\Controllers\SocialAccountsController::class, 'index'])
                    ->name('user-social-accounts.index');

                // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
                Route::delete('/user/social-accounts/{provider}', [\Simtabi\Laranail\AuthKit\Social\Http\Controllers\SocialAccountsController::class, 'destroy'])
                    ->middleware(\Simtabi\Laranail\AuthKit\Social\Http\Middleware\ConfirmPasswordBeforeUnlink::class)
                    ->name('user-social-accounts.destroy');
            });
        });
    }

    private static function csrfMiddleware(): string
    {
        foreach ([
            'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
            'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
            'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
        ] as $class) {
            if (class_exists($class)) {
                return $class;
            }
        }

        return 'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery';
    }

    private static function presetAvailable(string $preset): bool
    {
        // @facade-call-exempt: Static route composition API registers Laravel routes or reads the current mount at call time.
        return class_exists($preset) && function_exists('config') && config()->has('laranail.authkit-preset');
    }
}
