# Piwigo (trial)

A family-facing photo gallery to try out next to Immich. Internal only:
<https://piwigo.cobbler.gordns.net> on the internal gateway. Immich is untouched.

| File | What it makes |
|---|---|
| `namespace.yml` | `piwigo` namespace, allowed on the internal gateway |
| `piwigo-secrets.yml` | `ExternalSecret` for the MariaDB passwords (from OpenBao) |
| `mariadb.yml` | MariaDB 12.3 StatefulSet + Service, 2Gi Longhorn volume |
| `piwigo.yml` | Piwigo 16.5.0 (official image) Deployment, 20Gi Longhorn volume, Service, HTTPRoute |
| `piwigo-netpol.yml` | Cilium policies: Piwigo egress (DNS, MariaDB, piwigo.org, Authentik); MariaDB reachable only from Piwigo |
| `galleries-nfs.yml` | Static NFS PV + PVC for the NAS photo folder, mounted read-only at `galleries/` |
| `init-script/init-script.sh` | The image's startup script, patched to leave `galleries/` alone |
| `kustomization.yaml` | Lists the above and builds the `piwigo-oidc-plugin` and `piwigo-init-script` ConfigMaps |
| `oidc-plugin/` | Patched OpenID Connect plugin (Authentik login + group sync), installed by an init container |

## Before merging

Create the database passwords in OpenBao (the ExternalSecret reads them):

```sh
bao kv put secret/external-secrets/piwigo/db \
  root_password="$(openssl rand -base64 24)" \
  password="$(openssl rand -base64 24)"
```

## First run

1. Open <https://piwigo.cobbler.gordns.net>. Piwigo sends you to its installer.
2. Database settings:
   - Host: `piwigo-db:3306`
   - User: `piwigo`
   - Password: `kubectl -n piwigo get secret piwigo-db -o jsonpath='{.data.MARIADB_PASSWORD}' | base64 -d`
   - Database: `piwigo`
   - Table prefix: `piwigo_` (default)
3. Create the admin (webmaster) account and log in.

Mail isn't wired up: the image's postfix only delivers locally, so password
resets and notifications go nowhere until an SMTP plugin/config and an egress
rule for it are added.

## Getting photos in (later)

Piwigo has two ways in, and they can be mixed:

- **Upload** (web uploader, or a Lightroom publish plugin using Piwigo's API).
  Files land in `upload/` on the Piwigo volume and albums are made in Piwigo.
  Uploads are sent in chunks, so the image's 32 MB nginx body limit doesn't
  stop large files.
- **Sync from a folder.** Anything under `galleries/` becomes albums (one per
  folder, nested folders = nested albums), and *Admin > Tools >
  Synchronize* picks up new files. Sync albums mirror the folders: you can't
  move photos between them inside Piwigo.

### NAS folder at `galleries/` (read-only NFS)

`galleries-nfs.yml` is a static NFS PersistentVolume + PVC, mounted read-only
at `/var/www/html/piwigo/galleries`. **Fill in `server` and `path` there
before merging**; with the placeholders the pod can't start.

The image's stock `/init-script.sh` runs with `set -e` and, at every start,
does a recursive `setfacl` and `chown` over everything under
`/var/www/html/piwigo` (and copies Piwigo's code there on install or
upgrade, including `galleries/index.php`). On a read-only mount that fails
and the container never starts (checked: `cp: can't create
'.../galleries/index.php': Read-only file system`, then s6 gives up); on a
writable one it would re-own your photos. So `init-script/init-script.sh`, a
copy of the 16.5.0 image's script with only those three steps told to skip
`galleries/`, is mounted over it from a ConfigMap. When you bump the image
tag, re-copy the script from the new image
(`docker run --rm --entrypoint cat piwigo/piwigo:<tag> /init-script.sh`) and
re-apply the changes (diff against the old copy).

Permissions: the files keep their NAS owners. Piwigo's nginx and php-fpm run
as `nginx` (uid 100, gid 101) and switch users with the image's own groups,
so a pod `supplementalGroups` doesn't reach them. Folders need to be readable
and searchable by others (`chmod -R o+rX`), or owned by uid 100 / gid 101 on
the NAS side. Piwigo writes thumbnails and sizes to `_data/` on the Longhorn
volume, never into `galleries/`.

File and folder names: by default sync skips any name with characters other
than `a-z A-Z 0-9 - _ .`, so spaces and accents are skipped. To allow them,
add to `local/config/config.inc.php` (*Admin > Plugins > LocalFiles
Editor*) one of the examples from Piwigo's `config_default.inc.php`, e.g.
`$conf['sync_chars_regex'] = '/^[-_.\p{L}\p{N}\p{Z}()\[\]]+$/u';`
(letters, digits and spaces in any language). The web uploader has no such
limit.

Export JPEGs for Piwigo rather than pointing it at the TIFF masters: browsers
can't show TIFF, and every size Piwigo shows would have to be generated from
large scans.

## People names: Lightroom keywords to Piwigo tags

Checked in Piwigo 16.5.0's source (`include/config_default.inc.php`,
`admin/include/functions_metadata.php`):

- Piwigo reads **IPTC Keywords** (`2#025`) into **tags**, but only when
  `$conf['use_iptc'] = true;` (off by default). Set it in
  `local/config/config.inc.php` (Admin > Plugins > LocalFiles Editor, or edit
  the file on the volume).
- It reads them when a photo is added by sync or upload, and when you run
  *Synchronize* with "synchronize metadata" (or per photo/batch in the batch
  manager). A metadata sync **replaces** a photo's tags with what's in the file,
  so tags added by hand in Piwigo are lost on re-sync.
- It reads IPTC through PHP's `getimagesize()` (the APP13 block), i.e. from
  JPEGs. It does **not** read XMP (`dc:subject`, `lr:HierarchicalSubject`), so
  keyword hierarchy (`People/Jane`) isn't kept; you get the flat names that
  Lightroom writes to IPTC Keywords on export.
- Keywords are split on `.`, `,` and `;` by default, so a name with a period
  ("J. R. Smith") would be split into pieces. To keep it whole:
  `$conf['metadata_keyword_separator_regex'] = '/[,;]/';`
- Each tag gets its own page listing every photo with it, which gives a
  per-person page.

Not checked yet: that a Lightroom Classic JPEG export of these scans actually
carries IPTC-IIM Keywords and not only XMP. Check one export with
`exiftool -IPTC:Keywords -XMP:Subject file.jpg`.

## Login via Authentik, with group sync

`oidc-plugin/` holds a patched copy of the community OpenID Connect plugin
(jasperweyne/PiwigoOpenIdConnect 1.0.4, last upstream change 2021). The
patched 1.1.0 adds **group sync**: at each login and token refresh it sets the
user's Piwigo groups from Authentik's `groups` claim, so album permissions
follow Authentik group membership. It also fixes what broke on Piwigo 16 /
PHP 8.4. What changed: `oidc-plugin/README.md`.

How it gets installed: the `install-oidc-plugin` init container copies the
files from the `piwigo-oidc-plugin` ConfigMap (built by `kustomization.yaml`
from `oidc-plugin/`) into `plugins/OpenIdConnect` on the volume at every pod
start. `vendor.tar.gz` is the plugin's `composer install --no-dev` output,
kept as a tarball so the ConfigMap stays under 1 MiB.
`piwigo-netpol.yml` lets Piwigo reach `auth.joshgordon.app` (same block as
miniflux).

### Group sync rules

- Only groups whose names start with `piwigo-` (case-insensitive) are
  managed. A user is added to the ones in their claim and removed from the
  other `piwigo-` groups. Groups without the prefix, made by hand in Piwigo,
  are never touched. Piwigo group name = Authentik group name, prefix included.
- A `piwigo-` group that doesn't exist in Piwigo yet is created at the first
  login of someone in it. To set album permissions before anyone logs in,
  create the group in Piwigo by hand with the same name.
- If the claim is missing (e.g. the scope mapping isn't attached), nothing
  changes. An empty list removes all `piwigo-` groups.
- Optional "Admin group": its members get Piwigo `admin` at login; admins
  outside it go back to `normal`. Webmasters are never changed. Off by default.
- Changes in Authentik show up at the next login, or at the next token refresh
  if the `offline_access` scope is requested (Authentik issues refresh tokens
  only then). A disabled Authentik user is logged out at the next refresh.

### Authentik

1. *Applications > Providers > Create > OAuth2/OpenID Provider*:
   - Name `piwigo`, client type **Confidential**. Note the client ID and secret.
   - Redirect URI, strict:
     `https://piwigo.cobbler.gordns.net/plugins/OpenIdConnect/auth.php`
     (the plugin's admin page shows the exact URL it sends).
   - Signing key: the self-signed certificate (RS256).
   - Scopes: `openid`, `email`, `profile`, `offline_access`. Authentik's docs
     say `profile` includes group membership; the plugin's test button
     (below) shows whether `groups` actually arrives. If it doesn't, add a
     scope mapping that returns
     `{"groups": [g.name for g in request.user.ak_groups.all()]}` and
     select it.
2. *Applications > Create*: name `Piwigo`, slug `piwigo`, provider `piwigo`.
   Bind the family group(s) so only they can use it.
3. Make groups named `piwigo-…` (e.g. `piwigo-family`, `piwigo-cousins`) and
   add people.
4. Keep the client ID/secret in OpenBao too, e.g.
   `bao kv put secret/piwigo/oidc client_id=… client_secret=…`. The plugin
   reads its settings from Piwigo's database, so they're entered on its admin
   page rather than pulled by an ExternalSecret.

### Piwigo (after this is merged and the pod has restarted)

1. *Admin > Plugins*: activate **OpenId Connect** (version 1.1.0).
2. *Admin > Plugins > OpenId Connect* (settings):
   - Issuer URL `https://auth.joshgordon.app/application/o/piwigo/`
   - Client ID / secret from step 1
   - Scopes `openid profile email offline_access`
   - Preferred username `preferred_username`
   - Group sync: tick it, prefix `piwigo-`, create groups on. Save.
3. Click **Test authorization code flow**. It should say "Successful!" and
   list your groups and which ones sync manages.
4. Click **Create user with authorization code flow** to make your own
   Authentik-backed user, then as the local webmaster give it webmaster
   status (*Admin > Users*). Enabling a flow turns off local logins.
5. Tick **Enable Authorization Code Flow** and save.
6. Per album: *Edit > Permissions*, set it private and allow the `piwigo-…`
   groups that should see it.

While the gallery has no photos, Piwigo's "no photo yet" page takes over every
page for guests, the login page included. Add a photo first (or use that
page's "deactivate" link).

If a login setting locks everyone out: uncomment lines in
`oidc-plugin/conf.php` (e.g. `'authorization_code_flow' => false,`) and push.
That file overrides the database settings, and the new ConfigMap rolls the pod.

Logs: the plugin writes `[OpenIdConnect]` lines (groups created, status
changes, a missing claim, a refused registration) to Piwigo's log in
`_data/logs/` on the volume.

### Updating the plugin

Edit the files in `oidc-plugin/`. If `composer.json` changes, rebuild the
tarball from a checkout of the plugin:

```sh
composer install --no-dev
tar --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner \
  --exclude='*/tests' --exclude='*/docs' -cf - vendor | gzip -n -9 > vendor.tar.gz
```

If family should reach Piwigo from outside the LAN, a route on the external
gateway (`gateway.joshgordon.net/external` label on the namespace) is a
separate decision.

## Backups

Neither Longhorn volume has a recurring backup job here. If the trial sticks,
add one (or a `mariadb-dump` CronJob), since album structure, tags and
permissions live in the database.
