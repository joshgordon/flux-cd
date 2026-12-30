# Piwigo (trial)

A family-facing photo gallery to try out next to Immich. Internal only:
<https://piwigo.cobbler.gordns.net> on the internal gateway. Immich is untouched.

| File | What it makes |
|---|---|
| `namespace.yml` | `piwigo` namespace, allowed on the internal gateway |
| `piwigo-secrets.yml` | `ExternalSecret` for the MariaDB passwords (from OpenBao) |
| `mariadb.yml` | MariaDB 12.3 StatefulSet + Service, 2Gi Longhorn volume |
| `piwigo.yml` | Piwigo 16.5.0 (official image) Deployment, 20Gi Longhorn volume, Service, HTTPRoute |
| `piwigo-netpol.yml` | Cilium policies: Piwigo egress (DNS, MariaDB, piwigo.org); MariaDB reachable only from Piwigo |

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
  Synchronize* picks up new files. To use the Lightroom export folder, mount it
  read-only at `/var/www/html/piwigo/galleries` (e.g. an NFS volume from the NAS).
  Not wired here yet. Sync albums mirror the folders: you can't move photos
  between them inside Piwigo.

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

## Login via Authentik (later)

Not part of this first try. What it would take:

1. Install the community OpenID Connect plugin (jasperweyne/PiwigoOpenIdConnect)
   from Piwigo's plugin manager or by unzipping a release into `plugins/` on
   the volume. Check that it still works with Piwigo 16/17 first; it's a small,
   thinly maintained plugin.
2. In Authentik: an OAuth2/OIDC provider + application for Piwigo, redirect
   URI per the plugin's docs, and bind the family group to it.
3. Store the client id/secret in OpenBao. The plugin keeps its settings in
   Piwigo's database (set through its admin page), so they're entered there
   rather than pulled by an ExternalSecret.
4. Egress: allow `auth.joshgordon.app` and the external gateway's onward hops
   (CrowdSec bouncer, Authentik server), the same block miniflux-egress uses.
5. If family should reach it from outside the LAN, a route on the external
   gateway (`gateway.joshgordon.net/external` label on the namespace) is a
   separate decision.

## Backups

Neither Longhorn volume has a recurring backup job here. If the trial sticks,
add one (or a `mariadb-dump` CronJob), since album structure, tags and
permissions live in the database.
