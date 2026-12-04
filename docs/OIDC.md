# OAuth 2.0 and OpenID Connect

Auth provides a confidential-client authorization-code flow for applications such
as GitLab. Each client belongs to an existing Auth application. A member must be
active and have a role configured for that application; access is checked again
at token exchange and at `userinfo`.

Every authorization requires a fresh password, followed by every enabled factor:
TOTP first, then email if both are enabled. Existing Auth sessions do not bypass
these checks. There is no consent screen. Register only trusted applications:
registration authorizes release of the requested supported profile/email claims.
LDAP and ordinary Auth sessions remain separate.

The repository/entity adapters retain the lowercase method names required by
the League/OpenID Connect interfaces; module-facing methods use Colibri naming.

## Provider configuration

Configure the `oidc` mapping in the active Auth configuration:

```yaml
oidc:
  issuer: https://profile.auth.atg.loc
  private-key: /etc/colibri-auth-oidc/signing.pem
  encryption-key: /etc/colibri-auth-oidc/encryption.key
  trusted-proxies: []
```

The issuer must be an HTTPS origin without a trailing slash or path. Use the
profile host, whose `/` renders the Auth sign-in page, not the bundle-only Auth
host. Register that host under `auth-profile` before wildcard `auth` mappings in
the booth's `config/hosts.yaml`. The Auth module must be enabled on that domain.
The profile site and its configured Auth application must already work.

Only add actual reverse-proxy IP addresses to `trusted-proxies` when PHP receives
plain HTTP behind TLS termination. Direct nginx/FPM HTTPS requires no entry.
Forward `Authorization` to PHP and preserve the original HTTPS state. Both the
browser and GitLab must trust the issuer's certificate.

Provision a persistent RSA private key of at least 2048 bits and at least 32 bytes
of random encryption-key material. Keep both files outside the deployed booth;
the current CI recipe overwrites files there. The PHP service user must be able
to read them, but other users must not. Never commit them or include their
contents in module settings, process arguments, logs or build artifacts.

For an operator provisioning the production host once:

```sh
sudo -A install -d -o root -g www-data -m 0750 /etc/colibri-auth-oidc
sudo -A sh -c 'umask 077; test ! -e /etc/colibri-auth-oidc/signing.pem &&
  openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 \
    -out /etc/colibri-auth-oidc/signing.pem'
sudo -A sh -c 'umask 077; test ! -e /etc/colibri-auth-oidc/encryption.key &&
  openssl rand -out /etc/colibri-auth-oidc/encryption.key 64'
sudo -A chown root:www-data /etc/colibri-auth-oidc/signing.pem /etc/colibri-auth-oidc/encryption.key
sudo -A chmod 0640 /etc/colibri-auth-oidc/signing.pem /etc/colibri-auth-oidc/encryption.key
```

These are operator key-provisioning commands, not application CLI entry points.
Adjust the group if PHP runs under another identity. Do not regenerate keys on
every deployment. Back them up securely.

**Rotation:** changing the encryption key invalidates encrypted client-secret
hashes and pending browser interactions/authorization codes. Every client secret
must then be regenerated and updated at its consumer. Replacing the signing key
changes JWKS and invalidates outstanding JWTs; coordinate consumer key caches.
Multi-key rollover is not implemented. Neither rotation is transparent.

Email MFA uses the existing Tools SMTP configuration and the
`confirmation_login_<locale>` notice. SMTP must be enabled with a nonempty host
and `secure: tls` or `secure: ssl`; delivery failure prevents authorization.
Configure a notice for every active locale. Never use production mail delivery
for regression fixtures.

## Installation and CI

Fresh installation adds the OAuth dependencies, `oidc_clients` storage and
`auth-routes.yaml` through the module installer. Run the booth's normal migration
before registering clients, and invalidate the affected host's storages cache
after storage metadata changes.

The production template uses `https://profile.auth.colibrilab.pro` and the
persistent key paths above. The private CI deployment translates that issuer to
`https://profile.auth.atg.loc`, alongside the existing domain replacements.
Keys are intentionally not generated or copied by CI.

For an existing booth updated with Composer, do not assume configuration is
upgraded automatically: the root blank project registers `post-package-install`,
not `post-package-update`, and the Auth installer does not overwrite existing
configuration. Merge the `oidc`, `routes` and `oidc_clients` definitions into the
active configuration while preserving local settings. Install/link the route
file, invalidate storages cache, run migrations, and rebuild the Auth/profile
bundles using the configured hosts and locales.

The existing CI builds a fresh booth, synchronizes it to production, then runs
migration and bundle scripts. Its recipe currently suppresses script errors;
a green pipeline alone is not proof that migration or OAuth works. Verify the
deployed metadata and an actual login. This implementation has been tested on
an isolated local booth, not deployed to Auth or connected to production GitLab.

## Register a client

In the Auth administration storage editor:

1. Create an **OpenID Connect clients** record with a descriptive name, the
   intended Auth application, and the exact HTTPS callback URI. Leave it disabled.
2. Save it; Auth generates the immutable `client_id`.
3. Use **Create or rotate secret** from the record context menu. Copy the secret
   from the dialog's read-only text field directly to the consumer's private
   configuration; it is shown only once.
4. Enable and save the client.

For `gitlab.atg.loc`, the callback is exactly:

```text
https://gitlab.atg.loc/users/auth/openid_connect/callback
```

No wildcard redirects are supported. Creating/editing/deleting clients and
rotating secrets require authenticated, same-origin management POST requests and
the corresponding `sites.storages.auth.oidc_clients.*` permission. The generic
storage/lookup APIs omit stored client-secret hashes.

## GitLab OmniAuth

Keep a working local administrator account. Merge this example into the existing
`/etc/gitlab/gitlab.rb`; do not discard other providers or unrelated settings.
Insert the real client ID/secret privately on GitLab, never in chat.

Linux package installations use GitLab's bundled CA store, separately from the
operating system's store. For a private issuer CA, install its trusted root
certificate in `/etc/gitlab/trusted-certs/` and run
`sudo -A gitlab-ctl reconfigure`. A successful system `curl` does not prove that
GitLab trusts the issuer. Do not disable TLS certificate verification.

```ruby
gitlab_rails['omniauth_enabled'] = true
gitlab_rails['omniauth_allow_single_sign_on'] = ['openid_connect']
gitlab_rails['omniauth_block_auto_created_users'] = false
gitlab_rails['omniauth_providers'] = [
  {
    name: 'openid_connect',
    label: 'Colibri Auth',
    args: {
      name: 'openid_connect',
      scope: ['openid', 'profile', 'email'],
      response_type: 'code',
      issuer: 'https://profile.auth.atg.loc',
      discovery: true,
      client_auth_method: 'basic',
      uid_field: 'sub',
      send_scope_to_token_endpoint: false,
      pkce: true,
      client_options: {
        identifier: '<CLIENT_ID>',
        secret: '<CLIENT_SECRET>',
        redirect_uri: 'https://gitlab.atg.loc/users/auth/openid_connect/callback'
      }
    }
  }
]
```

`sub` is the stable Auth member database ID, not a mutable login or email.
Automatic creation does not grant GitLab administrator privileges. Existing
accounts must be linked deliberately using GitLab's supported identity-linking
workflow; automatic email linking is not enabled by this example.

After the operator applies the GitLab configuration, run
`sudo -A gitlab-ctl reconfigure` and test the **Colibri Auth** sign-in button:
password, enabled MFA, callback, and the resulting GitLab identity. Reconfigure
can briefly interrupt GitLab. Do not claim integration success from discovery
or token tests alone.

References:
- [GitLab OpenID Connect configuration](https://docs.gitlab.com/administration/auth/oidc/)
- [GitLab common OmniAuth settings](https://docs.gitlab.com/integration/omniauth/)

## Technitium DNS Server SSO

Technitium uses ASP.NET OpenID Connect with the authorization-code flow,
`response_mode=form_post`, PKCE S256 and form-body client credentials. Its
callback is `<console-origin>/sso/callback`.

Prerequisites:

1. Enable HTTPS for the Technitium web console with a certificate trusted by
   the browsers (for example from the ATG CA), e.g.
   `https://technitium.atg.loc:53443`. The SSO correlation cookies are
   `SameSite=None; Secure`, and Auth accepts only HTTPS callbacks.
2. The Technitium host must trust the CA of the Auth issuer certificate, and
   Technitium's own resolver must resolve the issuer host
   (`profile.auth.atg.loc`).
3. Keep a working local Technitium administrator for recovery.

Register an Auth client whose application holds the roles to map, with the
callback, for example:

```text
https://technitium.atg.loc:53443/sso/callback
```

Technitium SSO settings:

| Field | Value |
| --- | --- |
| Authority | `https://profile.auth.atg.loc` |
| Metadata Address | `https://profile.auth.atg.loc/.well-known/openid-configuration` |
| Client ID / Secret | from the Auth client record |
| Scopes | `openid profile email groups` |
| Group Map | Auth role name (e.g. `admin`) → Technitium group (e.g. `Administrators`) |

The `groups` claim contains the member's role names that are defined in the
client's Auth application (the same set as the LDAP `memberOf` mapping).
Technitium uses `sub` as the SSO identifier and `preferred_username` as the
user name. Saving SSO settings restarts the Technitium web service.

## Protocol and limits

| Endpoint | Method |
| --- | --- |
| `/.well-known/openid-configuration` | GET |
| `/oauth/jwks` | GET |
| `/oauth/authorize` | GET |
| `/oauth/token` | POST, form URL-encoded |
| `/oauth/userinfo` | GET, bearer token |

Supported scopes are `openid`, `profile`, `email`, `groups`; ID tokens use
RS256. Response modes `query` and `form_post` are supported.
Client authentication supports HTTP Basic and form-body credentials. PKCE, when
used, requires S256; `plain` is rejected. Authorization codes are single-use and
expire after two minutes; access/ID tokens last ten minutes. Browser interactions
last ten minutes; emailed codes last at most five minutes.

Memcached stores ephemeral grants and interactions and must be shared by all PHP
processes for the issuer. Eviction/restart invalidates outstanding state. TOTP
replay protection applies to OAuth interactions; it is not shared with LDAP or
legacy Auth login. Revoking application access prevents new exchanges and
userinfo calls but does not log out an already-established GitLab session.

Refresh tokens, implicit/password/client-credentials grants, consent management,
RP logout, `prompt=none`, `max_age` and request objects are not supported.
