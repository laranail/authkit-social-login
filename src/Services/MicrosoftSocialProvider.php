<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Services;

use RuntimeException;
use GuzzleHttp\RequestOptions;
use SocialiteProviders\Manager\OAuth2\User;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;

/**
 * Sign in with Microsoft (Entra ID and personal accounts) through the v2.0 endpoints and OpenID
 * Connect userinfo.
 *
 * The identity is `sub`, which Microsoft issues per application and never changes. The address is
 * carried for display only: SocialProvider::MICROSOFT asserts no verification, so it never links
 * or provisions by address.
 */
class MicrosoftSocialProvider extends AbstractProvider
{
    /** @var array<int, string> */
    protected $scopes = ['openid', 'profile', 'email'];

    protected $scopeSeparator = ' ';

    /** @return list<string> */
    public static function additionalConfigKeys(): array
    {
        return ['tenant'];
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase(url: $this->authority() . '/oauth2/v2.0/authorize', state: $state);
    }

    protected function getTokenUrl(): string
    {
        return $this->authority() . '/oauth2/v2.0/token';
    }

    /** @return array<string, mixed> */
    protected function getUserByToken($token): array
    {
        $response = $this->getHttpClient()->get(
            uri: 'https://graph.microsoft.com/oidc/userinfo',
            options: [
                RequestOptions::HEADERS => [
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ],
            ],
        );

        $data = json_decode(json: (string) $response->getBody(), associative: true);

        if (! is_array($data)) {
            throw new RuntimeException('Unable to decode Microsoft user info response.');
        }

        return $data;
    }

    /** @param array<string, mixed> $user the provider's decoded JSON userinfo payload */
    protected function mapUserToObject(array $user): User
    {
        return (new User)
            ->setRaw(user: $user)
            ->map(attributes: [
                'id'       => $user['sub'] ?? null,
                'nickname' => null,
                'name'     => $user['name'] ?? null,
                'email'    => $user['email'] ?? null,
                'avatar'   => null,
            ]);
    }

    /** `common` admits any account; `organizations`, `consumers` or one directory narrow it. */
    private function authority(): string
    {
        $tenant = $this->getConfig('tenant', 'common');

        return 'https://login.microsoftonline.com/' . rawurlencode(is_string($tenant) && $tenant !== '' ? $tenant : 'common');
    }
}
