<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

use SensitiveParameter;
use Illuminate\Contracts\Config\Repository;
use Simtabi\Laranail\AuthKit\Social\Enums\SocialProvider;

/**
 * Social sign-in's step in AuthKit's chain: `AuthKit::configure()->social(fn (SocialSetup $social) => ...)`.
 * Each method writes `laranail.authkit-social-login`; whatever is not named keeps its configured value.
 */
final class SocialSetup
{
    /** @var list<string> */
    private array $providers = [];

    public function __construct(private readonly Repository $config) {}

    /**
     * Offer a provider. The ones named on the chain replace the configured list.
     *
     * @param list<string>|null $scopes
     * @param array<string, string> $with extra parameters for the redirect
     */
    public function provider(
        SocialProvider $provider,
        string $clientId,
        #[SensitiveParameter]
        string $clientSecret,
        ?string $redirect = null,
        ?array $scopes = null,
        array $with = [],
    ): self {
        $this->providers[] = $provider->value;
        $this->set('providers', array_values(array_unique($this->providers)));

        return $this->setGiven($provider->value, [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'redirect'      => $redirect,
            'scopes'        => $scopes,
            'with'          => $with === [] ? null : $with,
        ]);
    }

    public function linkByVerifiedEmail(bool $link = true): self
    {
        return $this->set('linking.by_verified_email', $link);
    }

    /** Guards, besides the primary one, on which a first provider sign-in may create an account. */
    public function registrationGuards(string ...$guards): self
    {
        return $this->set('registration.guards', array_values($guards));
    }

    public function guard(string $guard): self
    {
        return $this->set('web.guard', $guard);
    }

    public function prefix(string $prefix): self
    {
        return $this->set('web.prefix', $prefix);
    }

    public function routeNames(string $prefix): self
    {
        return $this->set('web.route_name_prefix', $prefix);
    }

    /** The whole web stack, so include `web`. */
    public function middleware(string ...$middleware): self
    {
        return $this->set('web.middleware', array_values($middleware));
    }

    public function afterLogin(string $path): self
    {
        return $this->set('web.after_login', $path);
    }

    public function failedRedirect(string $path): self
    {
        return $this->set('web.failed_redirect', $path);
    }

    public function usingPublishedRoutes(): self
    {
        return $this->set('web.routes_mode', 'published');
    }

    public function api(bool $requireBinding = true): self
    {
        return $this->set('api.enabled', true)->set('api.binding.required', $requireBinding);
    }

    public function disable(): self
    {
        return $this->set('enabled', false);
    }

    /** @param array<string, mixed> $values */
    private function setGiven(string $group, array $values): self
    {
        foreach ($values as $key => $value) {
            if ($value !== null) {
                $this->set("{$group}.{$key}", $value);
            }
        }

        return $this;
    }

    private function set(string $key, mixed $value): self
    {
        $this->config->set(SocialConfig::KEY . '.' . $key, $value);

        return $this;
    }
}
