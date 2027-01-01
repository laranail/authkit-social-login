<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | DEFAULTS TRUE, UNLIKE EVERY OTHER AUTHKIT SIBLING, AND THE DIFFERENCE IS
    | DELIBERATE. authkit-social-login, -ldap, -oauth and -tenancy default to false
    | because they are inert placeholders: installing one must not change how an
    | application authenticates.
    |
    | This package is not that. It carries social login that used to live inside
    | laranail/authkit, so an application upgrading across the extraction has it
    | already configured and already in use. Defaulting to false would switch
    | social login off during a routine `composer update`, with no error and
    | nothing in the logs -- the buttons would simply stop appearing.
    |
    | Set AUTHKIT_SOCIAL_ENABLED=false to turn it off deliberately.
    |
    */

    'enabled' => (bool) env(key: 'AUTHKIT_SOCIAL_ENABLED', default: true),

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Moved here from laranail.authkit.social when social login left the core.
    |
    | THE ENV VARIABLE NAMES ARE UNCHANGED ON PURPOSE. They sit in deployed .env
    | files; renaming them would break every existing installation silently, with
    | credentials simply resolving to null. Only the config KEY moved.
    |
    | SocialServiceProvider copies each block into Laravel's own `services.*`,
    | which is where Socialite reads credentials from.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Social sign-in over the API
    |--------------------------------------------------------------------------
    |
    | Off by default: it widens the authentication surface, and an application that only serves a
    | browser has no use for it. Turn it on for a SPA or native client.
    |
    | The flow is authorization-code, not token-exchange. The client asks for a URL, opens it, and
    | posts back the code; this package performs the exchange with its own client secret. Accepting
    | an access token the client already holds is deliberately not offered -- a provider's userinfo
    | response carries no audience claim, so a token minted for another application cannot be told
    | apart from one minted for this one.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Unlinking a provider
    |--------------------------------------------------------------------------
    |
    | Removing a linked provider is the one social operation that can lock someone out permanently,
    | so by default the last remaining link cannot be removed.
    |
    | The obvious alternative -- allow it when the user has a password -- does not work here. Social
    | provisioning writes Hash::make(Str::random(32)), a password the user has never seen, so the
    | column is populated for exactly the accounts most at risk and nothing in a hash tells a chosen
    | password from a generated one.
    |
    | An application that records whether a password was actually chosen can answer that question and
    | set this to true. Everyone else should leave it alone: a user who wants to remove their only
    | provider sets a password first through the ordinary reset flow.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Linking
    |--------------------------------------------------------------------------
    |
    | Whether finishing a provider callback may attach an unlinked identity to
    | whoever happens to be signed in at that moment.
    |
    | Off, because being signed in is not consent: an unattended session, or a
    | callback a user was walked into, would add a permanent new way into the
    | account that its owner never chose. Connecting a provider deliberately is
    | AuthKit's IdentityLinkingInterface, which requires a recently confirmed
    | credential and a single-use attempt bound to the user who started it.
    |
    | Turn it on only to keep an existing integration working while it moves to
    | that flow. It is deprecated and will be removed.
    |
    */

    'linking' => [
        'implicit_on_callback' => (bool) env(key: 'AUTHKIT_SOCIAL_IMPLICIT_LINKING', default: false),

        // A model without MustVerifyEmail whose `email_verified_at` is empty is not linked by
        // address: whoever registered it never proved it. Set true only if nobody can register in
        // an address they do not hold.
        'trust_unverified_accounts' => false,

        // A provider that proved an address signs into the account holding it and links itself.
        // Set false to refuse that: the holder signs in their usual way and connects the provider.
        'by_verified_email' => true,
    ],

    /*
     * A first provider sign-in creates an account on the primary guard (`laranail.authkit.guard`)
     * only. List the other guards that may, such as ['partner']. An authkit-preset mount with
     * `registration => true` counts too.
     */
    'registration' => [
        'guards' => [],
    ],

    'unlink' => [
        /*
         * Removing a provider asks for a recent password unless the account is recorded as never
         * having chosen one. An account with nothing recorded (every migrated user) is asked. Set
         * false to ask only an account recorded as having chosen its password.
         */
        'confirm_unrecorded_password' => (bool) env(key: 'AUTHKIT_SOCIAL_UNLINK_CONFIRMS_UNRECORDED', default: true),

        /*
         * @deprecated since the release after 0.2.1, removed in 1.0. Read only for an account with no
         * recorded password origin: with laranail/password installed, AuthKit records whether each
         * password was chosen, and this switch is ignored for that account. Install it instead.
         */
        'trust_password_column' => (bool) env(key: 'AUTHKIT_SOCIAL_UNLINK_TRUSTS_PASSWORD', default: false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Session-less sign-in (API)
    |--------------------------------------------------------------------------
    |
    | An API client has no cookie session, so Socialite's session-bound `state`
    | cannot protect it. Instead the redirect leg records the attempt in the
    | cache and hands the client a `state` and a secret `binding`; the callback
    | is refused unless both come back, for the same provider and guard, within
    | `ttl` seconds (ten minutes at most), and each attempt works once.
    |
    | Setting `required` to false restores the old stateless exchange, which
    | REMOVES the API's protection against login CSRF and against the replay of
    | a leaked authorization code. It exists only for a client that cannot be
    | updated in step with the server; turn it back on as soon as it can.
    |
    | `store` names the cache store attempts live in (null: the default). With
    | more than one application server it must be one they all share.
    |
    | `pkce` lists the providers asked for PKCE (S256) as well. X always uses it.
    | Add a provider only once it supports PKCE for a confidential client.
    |
    */

    'api' => [
        'enabled' => (bool) env(key: 'AUTHKIT_SOCIAL_API_ENABLED', default: false),
        'binding' => [
            'required' => (bool) env(key: 'AUTHKIT_SOCIAL_API_REQUIRE_BINDING', default: true),
            'ttl'      => (int) env(key: 'AUTHKIT_SOCIAL_API_BINDING_TTL', default: 600),
            'store'    => env(key: 'AUTHKIT_SOCIAL_API_BINDING_STORE'),
        ],
        'pkce' => ['google', 'github', 'x'],
    ],

    'web' => [
        'guard'             => env(key: 'AUTHKIT_SOCIAL_GUARD', default: env(key: 'AUTHKIT_PRESET_GUARD', default: 'web')),
        'prefix'            => env(key: 'AUTHKIT_SOCIAL_WEB_PREFIX', default: env(key: 'AUTHKIT_PRESET_WEB_PREFIX', default: 'auth')),
        'route_name_prefix' => env(key: 'AUTHKIT_SOCIAL_ROUTE_NAME_PREFIX', default: 'laranail-social.'),
        'middleware'        => ['web'],
        'after_login'       => env(key: 'AUTHKIT_SOCIAL_AFTER_LOGIN', default: env(key: 'AUTHKIT_PRESET_AFTER_SOCIAL_LOGIN', default: '/dashboard')),
        'failed_redirect'   => env(key: 'AUTHKIT_SOCIAL_FAILED_REDIRECT', default: '/login'),
        'routes_mode'       => env(key: 'AUTHKIT_SOCIAL_ROUTES_MODE', default: 'package'),

        // Browser sign-in redirects and callbacks allowed per address each minute.
        'throttle_per_minute' => 60,

        // Providers asked for PKCE (S256) on the browser sign-in and connect flows.
        'pkce' => ['google', 'github', 'x'],
    ],

    'providers' => ['google'],

    'ui' => [],

    'google' => [
        'client_id'     => env(key: 'AUTHKIT_GOOGLE_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_GOOGLE_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_GOOGLE_REDIRECT'),
        'scopes'        => ['openid', 'profile', 'email'],

        /*
         * Optional parameters passed to the provider on the redirect. Google reads `hd` to restrict
         * sign-in to one Workspace domain and `prompt` to force account selection. Do not pass
         * reserved keys such as `state` or `response_type`.
         */
        'with' => [],
    ],

    /*
     * Apple's client_secret is not a static string: it is a short-lived ES256 JWT signed
     * with the .p8 key from your Apple developer account, and Apple caps its lifetime at
     * six months. Generate it out of band and rotate it before it expires, or every Apple
     * sign-in starts failing on a date nothing in this repository records.
     *
     * The client_id is the Services ID, not the App ID.
     */
    'apple' => [
        'client_id'     => env(key: 'AUTHKIT_APPLE_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_APPLE_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_APPLE_REDIRECT'),
        'scopes'        => ['name', 'email'],
    ],

    /*
     * The driver key is `x`, which resolves straight to Socialite's OAuth 2 XProvider.
     *
     * The legacy `twitter` key is deliberately not used: SocialiteManager::createTwitterDriver()
     * falls back to an OAuth 1.0a provider unless the config carries `oauth => 2`, and that
     * provider wants `identifier`/`secret` rather than `client_id`/`client_secret` -- it throws
     * before it ever redirects, and never returns `confirmed_email`.
     *
     * `confirmed_email` only arrives when "Request email from users" is enabled on the app in X's
     * developer dashboard. Without it the address is absent and no X login can link.
     */
    'x' => [
        'client_id'     => env(key: 'AUTHKIT_X_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_X_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_X_REDIRECT'),
        'scopes'        => ['users.read', 'users.email', 'tweet.read'],
    ],

    /*
     * The slug stays `linkedin` because it is stored data, but SocialProvider::LINKEDIN->driver()
     * resolves to `linkedin-openid` and this block is published under that key. Socialite's
     * `linkedin` driver is the legacy API, whose projection carries no `email_verified` at all.
     */
    'linkedin' => [
        'client_id'     => env(key: 'AUTHKIT_LINKEDIN_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_LINKEDIN_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_LINKEDIN_REDIRECT'),
        'scopes'        => ['openid', 'profile', 'email'],
    ],

    'paypal' => [
        'client_id'     => env(key: 'AUTHKIT_PAYPAL_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_PAYPAL_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_PAYPAL_REDIRECT'),
        'sandbox_mode'  => (bool) env(key: 'AUTHKIT_PAYPAL_SANDBOX_MODE', default: true),
        'scopes'        => ['openid', 'profile', 'email'],
    ],

    // GitHub's /user/emails endpoint identifies the verified primary email.
    'github' => [
        'client_id'     => env(key: 'AUTHKIT_GITHUB_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_GITHUB_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_GITHUB_REDIRECT'),
        'scopes'        => ['user:email'],
    ],

    // Facebook supports explicit account linking; its email is not a verification claim.
    'facebook' => [
        'client_id'     => env(key: 'AUTHKIT_FACEBOOK_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_FACEBOOK_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_FACEBOOK_REDIRECT'),
        'scopes'        => ['email'],
    ],

    /*
     * GitLab vouches for the address through `confirmed_at`: a changed address is held as
     * unconfirmed until it is confirmed. `host` points at a self-managed instance; such an instance
     * vouches only as far as its own email-confirmation setting, so enable GitLab sign-in against
     * one only if it requires confirmation.
     */
    'gitlab' => [
        'client_id'     => env(key: 'AUTHKIT_GITLAB_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_GITLAB_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_GITLAB_REDIRECT'),
        'host'          => env(key: 'AUTHKIT_GITLAB_HOST', default: 'https://gitlab.com'),
        'scopes'        => ['read_user'],
    ],

    // Bitbucket's /user/emails endpoint identifies the confirmed primary address.
    'bitbucket' => [
        'client_id'     => env(key: 'AUTHKIT_BITBUCKET_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_BITBUCKET_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_BITBUCKET_REDIRECT'),
        'scopes'        => ['email'],
    ],

    /*
     * Sign in with Slack (OpenID Connect). The slug is `slack`, but the block is published under
     * `slack-openid`, the driver whose userinfo carries `email_verified`.
     */
    'slack' => [
        'client_id'     => env(key: 'AUTHKIT_SLACK_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_SLACK_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_SLACK_REDIRECT'),
        'scopes'        => ['openid', 'email', 'profile'],
    ],

    /*
     * Microsoft Entra ID and personal Microsoft accounts. Explicit linking only, like Facebook:
     * Microsoft's own documentation says its `email` claim is mutable and never to be used for
     * authorization, so it never matches or provisions an account by address. `tenant` is
     * `common` (any account), `organizations`, `consumers`, or one directory's ID or domain.
     */
    'microsoft' => [
        'client_id'     => env(key: 'AUTHKIT_MICROSOFT_CLIENT_ID'),
        'client_secret' => env(key: 'AUTHKIT_MICROSOFT_CLIENT_SECRET'),
        'redirect'      => env(key: 'AUTHKIT_MICROSOFT_REDIRECT'),
        'tenant'        => env(key: 'AUTHKIT_MICROSOFT_TENANT', default: 'common'),
        'scopes'        => ['openid', 'profile', 'email'],
    ],

];
