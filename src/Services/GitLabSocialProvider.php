<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Services;

use RuntimeException;
use GuzzleHttp\RequestOptions;
use Laravel\Socialite\Two\GitlabProvider;
use SocialiteProviders\Manager\ConfigTrait;
use SocialiteProviders\Manager\Contracts\ConfigInterface;

/**
 * GitLab through REST API v4, with the address's confirmation exposed to AuthKit's identity resolver.
 *
 * Socialite's driver reads `/api/v3/user`, and GitLab's REST paths start with `/api/v4`, so the user
 * is read there instead, with the token in a header rather than the query string. A self-managed
 * instance is reached through the `host` setting, as Socialite's own driver allows.
 */
class GitLabSocialProvider extends GitlabProvider
{
    use ConfigTrait {
        setConfig as private applyConfig;
    }

    /** @return list<string> */
    public static function additionalConfigKeys(): array
    {
        return ['host'];
    }

    public function setConfig(ConfigInterface $config): static
    {
        $this->applyConfig($config);

        $host = $this->getConfig('host');

        return $this->setHost(is_string($host) ? $host : null);
    }

    /** @return array<string, mixed> */
    protected function getUserByToken($token)
    {
        $response = $this->getHttpClient()->get($this->host . '/api/v4/user', [
            RequestOptions::HEADERS => ['Authorization' => 'Bearer ' . $token],
        ]);

        $data = json_decode((string) $response->getBody(), true);

        if (! is_array($data)) {
            throw new RuntimeException('Unable to decode GitLab user response.');
        }

        return $data;
    }

    /** @param array<string, mixed> $user the provider's decoded JSON user payload */
    protected function mapUserToObject(array $user)
    {
        // `email` is the primary address, and GitLab keeps a changed address apart as unconfirmed
        // until it is confirmed, so a set `confirmed_at` vouches for the address returned here.
        $user['email_verified'] = is_string($user['confirmed_at'] ?? null)
            && $user['confirmed_at'] !== ''
            && is_string($user['email'] ?? null)
            && filter_var($user['email'], FILTER_VALIDATE_EMAIL) !== false;

        return parent::mapUserToObject($user);
    }
}
