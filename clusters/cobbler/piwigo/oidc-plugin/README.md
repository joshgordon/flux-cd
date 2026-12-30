# Piwigo OpenID Connect plugin (1.1.0, with group sync)

This is jasperweyne/PiwigoOpenIdConnect 1.0.4 (last upstream change
2021-09-24) with group sync added and fixes for Piwigo 16 / PHP 8.4. What
changed is listed under "Changes in 1.1.0" below; `tests/plan_test.php` covers
the group-sync rules.

## Changes in 1.1.0

Group sync (off until you tick it on the plugin's admin page):

- At each login, and each time the access token is refreshed, the user's
  Piwigo groups are set from the groups claim (default claim name `groups`,
  read from userinfo, then the ID token).
- Only groups whose names start with the prefix (default `piwigo-`,
  case-insensitive) are managed. The user is added to the ones in the claim and
  removed from the other prefixed ones. Groups without the prefix (made by hand
  in Piwigo) are never touched. Piwigo group names equal the provider's names,
  prefix included.
- Missing prefixed groups are created (can be turned off).
- If the claim is missing, nothing changes, so a broken scope mapping can't
  strip everyone's access. An empty list does remove all managed groups.
- Optional admin group: members get Piwigo's `admin` status at login, and
  `admin` users not in it go back to `normal`. Only normal and admin users are
  changed; webmasters, the main webmaster account, guests and generic accounts
  never are.
- The per-user album permission cache is cleared when anything changes.
- Log lines go to Piwigo's log (`_data/logs/log_<date>_<hash>.txt`).

Fixes:

- OpenID client library updated from jumbojett/openid-connect-php 0.9.2 to
  1.0.2 (phpseclib 3); its PHP 8.4 deprecation notices are muted at load,
  because Piwigo prints PHP notices in the page by default.
- Usernames and emails are escaped before they reach SQL (a name with an
  apostrophe used to break the login).
- A login whose username is already used by a local account now fails cleanly
  with a message, instead of writing a broken row.
- The redirect URL is set explicitly, and the one shown on the admin page is the
  one used.
- No crash, and no logout every time the access token expires, when the
  provider gives no refresh token. (Authentik gives one only with the
  `offline_access` scope.) A failed refresh logs the user out.
- Settings are saved without Piwigo's added backslashes, the save form checks
  Piwigo's security token, and settings added in new versions get defaults on
  existing installs.
- New installs create the user table as InnoDB utf8mb4 with a
  case-sensitive `sub` (the old MyISAM utf8 definition fails where `utf8`
  means utf8mb4).
- userinfo is fetched once per login instead of five times.

The admin page's "Test authorization code flow" button now also shows the
groups claim it received and which groups sync would manage.

Rebuilding `vendor/`: `composer install --no-dev` (PHP 8.2 platform pinned in
composer.json).

---

## Upstream README

OpenID Connect is a Piwigo plugin which allows single sign-on logins using the
OpenID Connect protocol. The protocol utilizes both the OpenID Connect Core and
the OpenID Connect Discovery specifications. The plugin supports both the
authorization code flow, as well as the (legacy) resource owner credentials
flow, otherwise known as the password flow. Although legacy and recommended
against, by enabling this flow, login through the Piwigo webservice API is
enabled.

Special thanks to jumbojett for the OpenID Connect library used in this plugin.

## License
This project is covered by the Apache 2.0 License, please refer to the LICENSE
file enclosed.

## Install
To install the plugin in a Piwigo installation, please download a release and
unzip it to the /plugins folder within your Piwigo installation. Enable the
plugin from Piwigo (it should be visible), and configure the plugin through the
admin. Test that your installation is functional before enabling a flow.

To install this repository, clone the repository or download its contents
manually. Note that at least, PHP 5.6 is required, and PHP 7.0 is recommended.
Also, Composer is required for downloading the dependencies, which can be done
by executing the shell command `composer install`.