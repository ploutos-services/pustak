# MODx sign-in at the door

MODx signs people in at the estate's door (Chowkidar, an OpenID Connect provider; design:
claude-shared `design/chowkidar-2030.md` §2.1). The door proves who the person is; MODx decides what
they may open, by plain MODx access control ("wall, not curtain"). A valid sign-in is never itself a
grant. The form-login and access model under it: `docs/modx-login-design.md`.

Each context is its own domain with its own session cookie, so each gated context has its own
`/sso-login`, `/sso-callback` and `/sso-logout` pages, and a sign-in establishes a session in the
context the person is on. Which domain serves which context is infra's: `shared/cmdb/placement.yaml`.

## Flow (authorization code with PKCE, server-side)

1. A protected page sends a refused reader to `unauthorized_page`, the **sso-unauthorized** page
   (`[[!unauthorizedNotice]]`). Signed out, it forwards the reader to `login_page`, the **sso-login** page
   (`[[!GoogleSSOStart]]`); signed in, it names the refusal. sso-login stores `state`, `nonce` and a PKCE verifier in the session and
   redirects to the door's authorize endpoint.
2. The door returns the browser to **sso-callback** (`[[!GoogleSSOCallback]]`) with `code` and `state`.
3. The callback checks `state`, exchanges `code` and the verifier at the door's token endpoint, then
   **verifies the id_token's signature against the door's published keys**, and its `iss`, `aud`,
   `exp`, `nonce` and `sid`. It requires a verified email.
4. **The gate:** the verified email maps to a MODx user by profile email. With `sso.auto_provision`
   0 (the default) an unknown email is denied.
5. `addSessionContext` and `OnWebLogin`, then a redirect to the stored same-site `returnUrl`, else
   the `userHome` router.

Failures show a reference code (SSO-00 to SSO-20, listed in the callback's header); a refused address
is named back to the person who used it.

## Elements

- `common/snippets/GoogleSSOStart.php`, `GoogleSSOCallback.php`, `GoogleSSOLogout.php`: the three pages.
  The Google names are historical; a renamed element deploys as a new one.
- `common/snippets/ssoBackchannelLogout.php`: ends every MODx session of a door session the door
  signed out (claude-shared `design/back-channel-logout-skunkworks.md`).
- `common/lib/SsoConfig.php`: the one reader of the door settings, shared by both halves of a sign-in
  and by `tableRenderer`'s token exchange.
- `common/snippets/unauthorizedNotice.php`: the refusal page.
- `setup/12-sso.py`: creates the settings and the sso-callback, sso-login, sso-logout, sso-unauthorized and
  back-channel pages per gated context, and points each context's `login_page` at sso-login,
  `unauthorized_page` at sso-unauthorized and `logout_page` at sso-logout (`setup/12-sso.py:243-251`). A re-run
  never blanks a secret.

## Settings (namespace `sso`)

| setting | meaning |
|---|---|
| `sso.oidc_issuer`, `sso.oidc_auth_endpoint`, `sso.oidc_token_endpoint`, `sso.oidc_jwks_uri`, `sso.oidc_userinfo_endpoint` | the door's endpoints, read by `SsoConfig` |
| `sso.oidc_client_id`, `sso.oidc_client_secret` | this context's door client |
| `sso.auto_provision` | 0: an unknown email is denied (default); 1: a user is created on first sign-in |
| `sso.provision_usergroup` | the user group new users join (default `Members`) |
| `sso.callback_path` | the callback's path (default `sso-callback`) |

Access stays in the manager: a person gets in when a MODx user exists with their door email as the
profile email and sits in the right resource group.
