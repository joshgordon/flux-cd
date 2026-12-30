# Changelog

## 1.1.0

Group sync:

- New "Group sync" settings: sync on/off, groups claim name (default
  `groups`), managed group prefix (default `piwigo-`), create missing groups,
  optional admin group.
- At login and at each access-token refresh, the user's managed Piwigo groups
  are set from the groups claim. Groups outside the prefix are never touched;
  a missing claim changes nothing.
- The "Test authorization code flow" button shows the groups claim received
  and which groups sync would manage.

Fixes and updates:

- jumbojett/openid-connect-php 0.9.2 -> 1.0.2 (phpseclib 3). Its PHP 8.4
  deprecation notices are muted while the class loads, since Piwigo shows PHP
  notices in pages by default.
- Usernames and emails are escaped before reaching SQL; a name with an
  apostrophe used to break login.
- A login whose username is taken by a local account fails with a message
  instead of writing a broken link row.
- The redirect URL is set explicitly and matches the one on the admin page.
- Expired access tokens without a refresh token no longer crash pages or log
  the user out; a failed refresh logs the user out.
- Settings are stored without Piwigo's added backslashes; the settings form
  checks Piwigo's security token; settings added in new versions get defaults
  on existing installs.
- New installs create the user table as InnoDB utf8mb4 with a case-sensitive
  `sub` (the old MyISAM utf8 definition fails where `utf8` means utf8mb4).
- userinfo is fetched once per login instead of five times.
- `global $conf` missing in the login-link handler; `$_SESSION` read without a
  default; exceptions narrowed to `\Exception` missed PHP `Error`s.

## 1.0.4 and earlier

See upstream: https://github.com/jasperweyne/PiwigoOpenIdConnect
