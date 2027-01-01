# Social accounts

The package registers a page listing the signed-in user's linked providers at
`GET /auth/user/social-accounts`; `DELETE /auth/user/social-accounts/{provider}` removes a link.
The page shows configured providers and whether each one is connected, as well as linked account
details and disconnect controls. When used with `authkit-preset`, the routes inherit its configured
guard, prefix, and middleware, and the preset dashboard links to the page when this package is
installed.

## An account claimed by its address's owner

When AuthKit claims an unverified account -- at a password reset, an emailed sign-in code, or a
provider sign-in that proves the address -- every provider linked to it is removed, because until
then any of them may have been the registrant's rather than the owner's. The listener is
`Listeners\RemoveLinkedIdentities`, on AuthKit's `AccountClaimed`. It runs inside the claim's
transaction and dispatches no `IdentityUnlinked`, since nobody chose to unlink anything.

## Disconnecting asks for the password

An account must give its password to remove a provider, unless it is recorded as never having chosen
one: in the request body, or
by having confirmed it within `auth.password_timeout`, the rule connecting uses. A wrong password
counts toward lockout. A JSON client gets 423 `password_confirmation_required`.

An account with nothing recorded, such as every migrated user, is asked. One that never knew its
password sets one through the reset flow. To stop asking, either record the origin for existing
accounts (laranail/password, `PasswordOrigin::Generated` for those a provider created) or set
`unlink.confirm_unrecorded_password` to `false`, which asks only an account recorded as having chosen
one. The rule is on the route
(`Http\Middleware\ConfirmPasswordBeforeUnlink`); code that calls `UnlinkSocialAccountInterface`
itself checks for itself.

## The last sign-in method

The last remaining social link cannot be removed by default. Socially provisioned accounts receive
a random password hash the user has never chosen, so the presence of a password column does not
prove that password sign-in is available. Users can add another sign-in method or reset their
password before removing their only provider.

AuthKit records that per account when [laranail/password](https://github.com/laranail/password) is
installed: registration, a reset and a password change mark the password as chosen, and claiming an
account or creating one from a provider marks it as generated. The last link can then be removed
exactly when its holder has chosen a password:

```bash
composer require laranail/password
php artisan migrate
```

It also needs `{"type": "vcs", "url": "https://github.com/laranail/password.git"}` in the
application's `repositories`. Accounts with nothing recorded yet keep their last link until they
next choose a password.

`unlink.trust_password_column` is deprecated and removed in 1.0. It is read only for an account with
nothing recorded, and it trusts any non-empty password, including the random one provisioning wrote,
so leave it off.

The account page disables removal when it would eliminate the user's final sign-in method.
Provider links remain listable and removable even if an optional provider integration is later
uninstalled.

See [social login](social-login.md) for how identities are linked in the first place.

---

[← Docs index](../README.md#documentation)
