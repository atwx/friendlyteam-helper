# friendlyteam-helper

"Sign in with FriendlyTeam" for Silverstripe 6 sites. An OpenID Connect client for
FriendlyTeam (friendlyteam) that either adds a login option next to the existing
ones (email and password, Silvergate, Google, …) or replaces the login.

It only talks to the provider's public OIDC endpoints (discovery, authorize, token,
JWKS); nothing of the provider's code or database is used, so it also works for
sites that are not part of the Friendly family.

## Install

```sh
composer require atwx/friendlyteam-helper
vendor/bin/sake db:build --flush   # adds Member.FriendlyTeamSubject
```

(Until it is on Packagist, add the VCS repository `https://github.com/atwx/friendlyteam-helper.git`.)

## Configure

Register the site in FriendlyTeam as a client (redirect URI
`https://<site>/friendlyteam/callback`, App-URL = the site's address), grant the people access, then set:

```dotenv
FRIENDLYTEAM_ISSUER="https://friendlyteam.atw.cx"
FRIENDLYTEAM_CLIENT_ID="my-site"
FRIENDLYTEAM_CLIENT_SECRET="…"
# optional
FRIENDLYTEAM_REDIRECT_URI="https://my-site.example/friendlyteam/callback"   # default: <site>/friendlyteam/callback
FRIENDLYTEAM_SCOPES="openid profile email"
FRIENDLYTEAM_TENANT_ID="1"   # only for a site without tenants of its own
```

Without the three required variables the option is not offered at all. The issuer must be
HTTPS (plain HTTP only for `localhost` / `*.ddev.site`).

## Tenants

FriendlyTeam checks every sign-in against a FriendlyTeam tenant. Ways to name it:

- **Site without tenants:** set `FRIENDLYTEAM_TENANT_ID` (the numeric ID of the FriendlyTeam tenant).
- **Site with tenants of its own** (e.g. one organisation per subdomain): implement
  `Atwx\FriendlyTeam\Tenancy\AppTenants` and register it.
  `currentKey()` returns the key of the site's tenant for this sign-in, `tenants()` lists all of them.
  Return `null` from `currentKey()` where the site has no tenant yet (its general login page): then
  FriendlyTeam takes the first of the person's tenants that gives them access to the app.

```yaml
SilverStripe\Core\Injector\Injector:
  Atwx\FriendlyTeam\Tenancy\AppTenants:
    class: App\Security\MyAppTenants
```

The sign-in then carries `app_tenant=<key>`; FriendlyTeam finds the tenant it is assigned to. Platform
administrators assign them in FriendlyTeam (*FriendlyApps → the app → Mandanten der App*); the list there
is fetched live from the site at `/friendlyteam/tenants`. FriendlyTeam asks with a token it signs
itself (short-lived, single-use, for this client only), which the helper checks against FriendlyTeam's
JWKS, so there is no second secret. Every site tenant belongs to exactly one FriendlyTeam tenant;
a FriendlyTeam tenant can have several.

## Reacting to a sign-in

After a sign-in the member gets `onFriendlyTeamSignIn(array $claims)` (an extension hook of `Member`), with the
verified ID token claims: `sub`, `email`, `app_tenant` (the site's tenant key, when the sign-in named one),
`app_tenants` (the site's tenants assigned to the FriendlyTeam tenant, when it did not), `tenant_id`,
`tenant_name` and `tenant_role` (the person's role in the FriendlyTeam tenant, e.g. `owner` or `viewer`). A site
can use it to give people their place in its own tenant, so that they do not arrive without access.

## Add or replace

*Add* is the default: a "Sign in with FriendlyTeam" button on the Silverstripe login page.

*Replace* (not yet tested): drop the other authenticators from the project config so only this
one remains, and keep an emergency way in (a local admin) before you rely on it.

## Behaviour

- The session cookie of the site must be `SameSite=Lax` (`SilverStripe\Control\Session.cookie_samesite`; the
  framework default is `Strict`): FriendlyTeam sends people back to the callback in a redirect from another
  site, and a `Strict` cookie is not sent then, so `state` and `nonce` would be gone.
- Authorization Code with PKCE (`S256`), one-time `state` and `nonce` in the session
  (valid 10 minutes), `RS256` ID tokens only, checked against the provider's JWKS (cached,
  one refresh on an unknown `kid`) for signature, `iss`, `aud`, `exp`, `iat`, `nonce`, `sub`
  and the tenant (`app_tenant` or `tenant_id`).
- Members are matched by `sub` (`Member.FriendlyTeamSubject`), **never** by email. An unknown
  `sub` creates a member without a usable password (`MemberProvisioner.allow_provisioning`,
  default on); if the email already belongs to another member the sign-in is refused.
  Roles, groups and passwords are never taken from the provider.
- Failures are logged (`error_log`) and shown as one generic message; there is no fallback
  to a successful login.
- `BackURL` only to local pages.

```yaml
Atwx\FriendlyTeam\Security\MemberProvisioner:
  allow_provisioning: false   # only members that are already linked may sign in
Atwx\FriendlyTeam\Control\FriendlyTeamController:
  remember_login: true        # "keep me signed in"
```

## Not yet implemented

Logout at FriendlyTeam (RP-initiated), back-channel logout, and giving a signed-in person
access to the site's tenant (they get a member, but are not added to the tenant). The FriendlyTeam `sid` is stored in the session
(`FriendlyTeamController::SESSION_SID_KEY`) for the logout work.

## Tests

The tests need a Silverstripe project (they use its framework and test database):

```sh
vendor/bin/phpunit vendor/atwx/friendlyteam-helper/tests/php
```
