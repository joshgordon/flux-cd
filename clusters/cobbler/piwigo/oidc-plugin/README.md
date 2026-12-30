# Piwigo OpenID Connect plugin, with group sync

A Piwigo plugin for single sign-on with any OpenID Connect provider
(Authentik, Keycloak, Authelia, Zitadel, Google, ...). It supports the
authorization code flow and the legacy resource owner credentials (password)
flow, which also enables login through Piwigo's web API.

This is a fork of [jasperweyne/PiwigoOpenIdConnect](https://github.com/jasperweyne/PiwigoOpenIdConnect)
by Jasper Weyne (upstream 1.0.4, 2021). Version 1.1.0 adds **group sync**:
each user's Piwigo groups follow the groups your provider sends, so album
permissions can be managed in the provider. It also brings the plugin up to
date for Piwigo 16 and PHP 8.4. See [CHANGELOG.md](CHANGELOG.md).

Thanks to Jasper Weyne for the original plugin, and to jumbojett for the
OpenID Connect library it uses.

## Requirements

- Piwigo 16 (tested on 16.5.0; older versions untested)
- PHP 8.2 or newer, with curl, json, mbstring and openssl (tested on 8.4;
  syntax and unit tests on 8.3)

## Install

Download `OpenIdConnect-<version>.zip` from the releases and unzip it into
Piwigo's `plugins/` folder, so you get `plugins/OpenIdConnect/main.inc.php`.
The folder must be named `OpenIdConnect`. Then activate **OpenId Connect** in
*Admin > Plugins* and open its settings.

From source: clone into `plugins/OpenIdConnect` and run
`composer install --no-dev`.

Upgrading from upstream 1.0.x: replace the folder. Existing settings and
linked users are kept; new settings get their defaults.

## Set up

1. In your provider, create an OpenID Connect client (confidential, with a
   secret) and register the redirect URI shown at the top of the plugin's
   "Authorization Code Flow" section:
   `https://<your-piwigo>/plugins/OpenIdConnect/auth.php`.
2. In the plugin's settings: issuer URL, client ID and secret. The rest is
   read from the issuer's `.well-known/openid-configuration`.
3. Scopes: `openid profile email`, plus whatever your provider needs for
   groups and refresh tokens (see below).
4. Set "Preferred username" to `preferred_username` (or another claim that is
   unique per user); otherwise usernames are the opaque `sub`.
5. Click **Test authorization code flow**. A new tab should say
   "Successful!" and list the groups it received.
6. Click **Create user with authorization code flow** to create your own
   provider-backed user, and give it webmaster status in *Admin > Users*
   while still logged in locally. **Enabling a flow turns off local Piwigo
   logins.**
7. Tick **Enable Authorization Code Flow** and save.

If a setting locks you out, edit `conf.php` in the plugin folder: anything
uncommented there overrides the settings stored in the database (e.g.
`'authorization_code_flow' => false,`).

Note: while the gallery has no photos, Piwigo's "no photo yet" page takes over
every page for guests, including the login page. Add a photo first, or use
that page's "deactivate" link.

## Group sync

Off by default; tick "Sync Piwigo groups from the groups claim".

- Runs at each login, and each time the access token is refreshed (only when
  the provider issues refresh tokens).
- Reads the groups claim (default name `groups`) from the userinfo response,
  then the ID token. It accepts a list of names or a single name.
- **Managed groups** are those whose names start with the prefix (default
  `piwigo-`, case-insensitive). Piwigo group names equal the provider's names,
  prefix included. The user is added to the managed groups in their claim and
  removed from the other managed ones. **Groups without the prefix are never
  touched**, so groups you make by hand in Piwigo keep working. An empty
  prefix manages every group (the admin page warns about this).
- Missing managed groups are created at the first login of someone in them
  (can be turned off). To set album permissions before anyone logs in, create
  the group in Piwigo by hand with the same name.
- **A missing claim changes nothing**, so a broken scope mapping can't strip
  everyone's access. An empty list does remove all managed groups.
- **Admin group** (optional, empty = off): members get Piwigo's `admin` status
  at login, and `admin` users not in it go back to `normal`. Only normal and
  admin users are changed; webmasters, the main webmaster account, guests and
  generic accounts never are.
- The per-user permission cache is cleared when something changes, so new
  album access applies on the next page.
- Log lines go to Piwigo's log (`_data/logs/`), tagged `[OpenIdConnect]`.

Then give albums access by group: *Album > Edit > Permissions*, private,
allow the groups.

### Provider notes

These are starting points; the **Test authorization code flow** button shows
what your provider actually sends.

- **Authentik**: issuer `https://<authentik>/application/o/<app-slug>/`. Its
  docs say the default `profile` scope includes group membership. Refresh
  tokens need the `offline_access` scope. If `groups` doesn't arrive, add a
  scope mapping returning
  `{"groups": [g.name for g in request.user.ak_groups.all()]}`.
- **Keycloak**: add a "Group Membership" mapper to the client (claim name
  `groups`, add to userinfo). With "Full group path" on, names start with
  `/`, so include it in the prefix or turn it off.
- Others: any claim holding a list of group names works; set its name in
  "Groups claim".

## Development

```sh
composer install --no-dev # the OpenID Connect library
php tests/plan_test.php   # unit tests for the group-sync rules
python3 build.py          # writes dist/OpenIdConnect-<version>.zip
```

The release zip is built from the tracked files plus `vendor/`, with the
version taken from `main.inc.php`.

Plugin URI points at GitHub on purpose: Piwigo checks piwigo.org for updates
by the extension id in that URI, and upstream's id would offer to replace this
fork with upstream's version.

## License

Apache License 2.0, see [LICENSE](LICENSE) and [NOTICE](NOTICE).
