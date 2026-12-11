# Architecture

How this package relates to the core and preset, and why it is a separate package.

## Where it sits

```
laranail/authkit            Simtabi\Laranail\AuthKit\           headless core + REST API
laranail/authkit-preset     Simtabi\Laranail\AuthKit\Preset\    Blade scaffolding
laranail/authkit-social-login             Simtabi\Laranail\AuthKit\Social\         this package
```

The family shares one root namespace and each sibling is a segment under it. Two packages mapping
nested PSR-4 prefixes is fine: Composer's loader matches the longest prefix first, so
`Simtabi\Laranail\AuthKit\Social\` resolves here and everything shallower resolves into the core.

## Why a separate package

Social login drags dependencies — a maintained Socialite toolkit and an OAuth client, rather than speaking either protocol directly — that most consumers of the core would pay for and
never use. Keeping it a sibling means the core stays small and this cost is opt-in.

The price of that choice is that the seams have to be real. A sub-package that cannot do its job
without editing the core is not extending the core, it is forking it.

The package owns the complete social login flow: provider configuration, Socialite integration,
routes and callback controllers, identity linking, migrations, connected-account management, and
the reusable Blade buttons. It can be installed independently or alongside the preset.

## Rules this package holds itself to

- **Never edit the core.** Everything goes through a published contract.
- **Every public name is vendor-scoped.** Config key, publish tags, and any view, translation,
  command or middleware name it later adds.
- **On by default, and this one differs from its siblings.** The package carries social login moved
  out of the core, so an upgrading application already has it configured — defaulting off would
  disable it during a routine `composer update` with nothing reported. The switch is
  `laranail.authkit-social-login.enabled`; a test asserts it defaults to **true**, and a second asserts it
  can still be turned off.
- **Compose, do not reimplement.** Laravel Socialite and `socialiteproviders/manager` do protocol
  work; this package owns routes, UI, identity linking, provisioning and the provider registry.
- **The rules never see the protocol.** Socialite stops at the callbacks, which turn its user into an
  `ExternalIdentity`. The lookup, link and sign-up contracts take that object, so an OIDC or SAML
  sign-in can reuse them, and `tests/Architecture/ProtocolNeutralContractsTest.php` fails when a
  contract names a Socialite type. `ExternalIdentity` lives here, not in AuthKit, because this
  package's lookup is its only reader; a sibling package that needs it without social login is the
  fact that would move it.

## Scope

- Socialite-backed providers — Google, Apple, X, LinkedIn, PayPal, GitHub, GitLab, Bitbucket, Slack,
  and Facebook and Microsoft (explicit linking)
- The redirect and callback halves of the OAuth consumer flow, as overridable abstract controllers
- Identity linking and just-in-time provisioning, including the `email_verified` matrix that decides
  when a social identity may attach to an existing account
- The `socials` table and its model — a polymorphic store of provider tokens and profile data
- A reusable Blade component and icons for social login buttons
- Standalone web routes, which inherit preset mounts when `authkit-preset` is installed

Out of scope, and deliberately so: **`laranail/authkit-oauth`** configures the Passport authorization server,
consent, scopes and OAuth clients. This package is the consumer half only.

---

[← Docs index](../README.md#documentation)
