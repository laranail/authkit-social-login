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

## The last sign-in method

The last remaining social link cannot be removed by default. Socially provisioned accounts receive
a random password hash the user has never chosen, so the presence of a password column does not
prove that password sign-in is available. Users can add another sign-in method or reset their
password before removing their only provider.

AuthKit records that per account in `password_set_at`: registration, a reset and a password change
set it, and claiming an account clears it. Publish its password-change migrations and the last link
can be removed exactly when its holder has chosen a password:

```bash
php artisan vendor:publish --tag=laranail::authkit-password-change-migrations
php artisan migrate
```

Accounts that existed before the column hold null until they next choose a password, so they keep
their last link until then.

`unlink.trust_password_column` is deprecated and removed in 1.0. It is read only while the column
is absent, and it trusted any non-empty password, including the random one provisioning wrote.

The account page disables removal when it would eliminate the user's final sign-in method.
Provider links remain listable and removable even if an optional provider integration is later
uninstalled.

See [social login](social-login.md) for how identities are linked in the first place.

---

[← Docs index](../README.md#documentation)
