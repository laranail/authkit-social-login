<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

/**
 * Applies a provider's configured `scopes` and `with` parameters to its driver before a redirect.
 *
 * Both sign-in legs that send a user to a provider need them -- the browser's and the API's -- so
 * they read them from one place. `with` is what carries Google's `hd` domain hint and
 * `prompt=select_account`; a leg that skipped it sent the user to a provider page that ignored them.
 */
final class ProviderOptions
{
    public static function apply(object $driver, string $slug): void
    {
        $settings = SocialConfig::get($slug, []);

        if (! is_array($settings)) {
            return;
        }

        if (! empty($settings['scopes']) && is_array($settings['scopes']) && method_exists($driver, 'scopes')) {
            $driver->scopes($settings['scopes']);
        }

        if (! empty($settings['with']) && is_array($settings['with']) && method_exists($driver, 'with')) {
            $driver->with($settings['with']);
        }
    }
}
