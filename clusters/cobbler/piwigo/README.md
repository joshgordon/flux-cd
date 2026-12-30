# Piwigo (trial)

A family-facing photo gallery to try out next to Immich. Internal only:
<https://piwigo.cobbler.gordns.net> on the internal gateway. Immich is untouched.

| File | What it makes |
|---|---|
| `namespace.yml` | `piwigo` namespace, allowed on the internal gateway |
| `piwigo-secrets.yml` | `ExternalSecret` for the MariaDB passwords (from OpenBao) |
| `mariadb.yml` | MariaDB 12.3 StatefulSet + Service, 2Gi Longhorn volume |
| `piwigo.yml` | Piwigo 16.5.0 (official image) Deployment (with an init container that installs the OIDC plugin and the `annex-view` bindfs sidecar), 20Gi Longhorn volume, Service, HTTPRoute |
| `piwigo-netpol.yml` | Cilium policies: Piwigo egress (DNS, MariaDB, piwigo.org, Authentik, GitHub release downloads); MariaDB reachable only from Piwigo |
| `annex-nfs.yml` | Static NFS PV + PVC for the whole NAS photo tree (the git-annex repo), read-only, used only by the `annex-view` sidecar |
| `init-script/init-script.sh` | The image's startup script, patched to leave `galleries/` alone |
| `kustomization.yaml` | Lists the above and builds the `piwigo-init-script` ConfigMap |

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

## Getting photos in

Piwigo has two ways in, and they can be mixed:

- **Upload** (web uploader, or a Lightroom publish plugin using Piwigo's API).
  Files land in `upload/` on the Piwigo volume and albums are made in Piwigo.
  Uploads are sent in chunks, so the image's 32 MB nginx body limit doesn't
  stop large files.
- **Sync from a folder.** Anything under `galleries/` becomes albums (one per
  folder, nested folders = nested albums), and *Admin > Tools >
  Synchronize* picks up new files. Sync albums mirror the folders: you can't
  move photos between them inside Piwigo.

### NAS photos at `galleries/`: git-annex, through a bindfs sidecar

The photos on the NAS are a git-annex repo (`/data/tank/pictures`): every
file under `LR Exports` is a symlink into `.git/annex/objects` at the annex
root. Mounting just `LR Exports` would leave every link pointing outside the
mount, and Piwigo's sync can't follow them. So, as on the Immich VM:

- `annex-nfs.yml` mounts the **whole annex** over NFS, read-only.
- The `annex-view` sidecar (in `piwigo.yml`) mounts that at `/annex` and runs
  `bindfs -o ro --resolve-symlinks --perms=a+rD "/annex/LR Exports" /view`.
  The view shows the links as the real files, read-only and readable by
  everyone, and shows nothing outside `LR Exports`.
- `/view` is an `emptyDir` with `Bidirectional` mount propagation in the
  sidecar and `HostToContainer` in the Piwigo container, mounted there at
  `/var/www/html/piwigo/galleries`. So Piwigo's `galleries/` is the contents
  of `LR Exports`.

**What the sidecar is allowed to do.** It runs `privileged: true`: root, all
capabilities, all host devices. Kubernetes requires a privileged container for
`Bidirectional` propagation, and that also covers what FUSE needs
(`/dev/fuse`, `CAP_SYS_ADMIN`), so there's nothing narrower to give it. What
it runs is only Debian's bindfs (`images/bindfs`, built by
`.github/workflows/bindfs-image.yml` to `ghcr.io/joshgordon/bindfs`), on a
read-only NFS mount, with no network rules of its own beyond the pod's. The
Piwigo container gets no extra privilege.

**Ordering and shutdown.** The sidecar is a native sidecar (an init container
with `restartPolicy: Always`, Kubernetes 1.29+, on by default; cobbler runs
1.36). Piwigo starts only after its startup probe sees a FUSE mount on
`/view`, so the image's init script and any sync always see the photos. On pod
stop, Kubernetes stops Piwigo first, then the sidecar, which unmounts `/view`
on SIGTERM so nothing is left mounted on the node. If bindfs dies, the sidecar
exits and is restarted; at start it clears a dead FUSE mount on `/view` first.
Piwigo's `galleries/` is a copy of the first mount (it started after it), so
it keeps the dead one; its liveness probe (`ls galleries/`) then fails and
Kubernetes restarts the Piwigo container onto the new mount, within about a
minute. Don't run a sync while that's happening: a sync that finds
`galleries/` empty or unreadable can drop the albums from Piwigo.

Annex files whose content isn't on the NAS (dropped, or never fetched) stay
broken symlinks in the view (bindfs shows them as unresolved links), and
Piwigo's sync won't add them. bindfs resolves one level of link, which is how
git-annex lays out locked files.

The image's stock `/init-script.sh` runs with `set -e` and, at every start,
does a recursive `setfacl` and `chown` over everything under
`/var/www/html/piwigo` (and copies Piwigo's code there on install or
upgrade, including `galleries/index.php`). On a read-only mount that fails
and the container never starts (checked: `cp: can't create
'.../galleries/index.php': Read-only file system`, then s6 gives up); on a
writable one it would re-own your photos. So `init-script/init-script.sh`, a
copy of the 16.5.0 image's script with only those three steps told to skip
`galleries/`, is mounted over it from a ConfigMap. It still applies with the
bindfs view. When you bump the image tag, re-copy the script from the new
image (`docker run --rm --entrypoint cat piwigo/piwigo:<tag> /init-script.sh`)
and re-apply the changes (diff against the old copy).

Permissions: in the view, every file reads as world-readable (`--perms=a+rD`),
so Piwigo's nginx/php-fpm user (uid 100, gid 101) can open it whatever its mode
on the NAS. On the NFS side, though, bindfs reads as root, which the NAS maps
to `nobody` if the export has `root_squash` (the default). Then the annex
objects and folders must still be readable by others on the NAS, or the
export needs `no_root_squash` (it's read-only) or `all_squash` with
`anonuid`/`anongid` set to the annex owner (3000). Piwigo writes thumbnails and
sizes to `_data/` on the Longhorn volume, never into `galleries/`.

ZFS: an NFS export doesn't reach into child datasets. If `LR Exports` or
`.git/annex` is its own dataset under `tank/pictures`, add `crossmnt` to the
export (or export it separately) or it shows up empty.

File and folder names: by default sync skips any name with characters other
than `a-z A-Z 0-9 - _ .`, so spaces and accents are skipped. To allow them,
add to `local/config/config.inc.php` (*Admin > Plugins > LocalFiles
Editor*) one of the examples from Piwigo's `config_default.inc.php`, e.g.
`$conf['sync_chars_regex'] = '/^[-_.\p{L}\p{N}\p{Z}()\[\]]+$/u';`
(letters, digits and spaces in any language). The web uploader has no such
limit.
This still applies with the bindfs view: `LR Exports` itself is the
`galleries/` root, so its own space doesn't matter, but every album folder
and file name under it is checked.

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

Plugin: [PiwigoOpenIdConnectNext](https://github.com/ProximApp/PiwigoOpenIdConnectNext)
2.2.0, a maintained fork of jasperweyne/PiwigoOpenIdConnect (README says
tested with Piwigo 16.5 on PHP 8.4; also in Piwigo's extension library,
eid 1049). It has groups management built in.

How it gets installed: the `install-oidc-plugin` init container downloads the
pinned release zip from GitHub, checks its sha256, and unpacks it to
`plugins/OpenIdConnect` on the volume, keeping a `conf.php` if there is one.
It downloads only when the installed version differs from `PLUGIN_VERSION`,
so normal restarts need no network. If the download or checksum fails, the
init container fails and the pod waits (the old plugin is left in place).
To update, bump `PLUGIN_VERSION` and `PLUGIN_SHA256` in `piwigo.yml`
(`curl -sL <release zip> | sha256sum`). Don't also update it from Piwigo's
plugin manager, or the two will fight.

`piwigo-netpol.yml` lets Piwigo reach `auth.joshgordon.app` (same block as
miniflux) and GitHub's release download hosts.

### How its group sync behaves (checked in its 2.2.0 source)

With *Enable groups management* on, at each **login** (not on token refresh)
it reads the groups claim from userinfo and makes that list the user's
**entire** set of Piwigo groups: missing groups are created, and every other
membership is removed, including ones added by hand in Piwigo. If the claim is
missing, groups are left alone; an empty list removes all of them. There is no
prefix filter, so the filtering is done in Authentik: a custom claim that
only carries the `piwigo-…` groups. Manage group membership in Authentik only.

### Authentik

1. *Customization > Property Mappings > Create > Scope Mapping*:
   - Name `Piwigo groups`, **Scope name** `piwigo`.
   - Expression:
     ```python
     return {
         "piwigo_groups": [
             group.name
             for group in request.user.ak_groups.all()
             if group.name.lower().startswith("piwigo-")
         ]
     }
     ```
     A separate claim name keeps it apart from the `groups` claim that
     Authentik's `profile` mapping may already send. Use the mapping's
     *Test* button on a family user to check the output, since
     `ak_groups` is the name in Authentik's docs examples and I couldn't test
     it against your version.
2. *Applications > Providers > Create > OAuth2/OpenID Provider*: name
   `piwigo`, client type **Confidential**, redirect URI (strict)
   `https://piwigo.cobbler.gordns.net/plugins/OpenIdConnect/auth.php`,
   signing key: the self-signed certificate. Scopes: the defaults
   (`openid`, `email`, `profile`) plus `Piwigo groups`.
3. *Applications > Create*: `Piwigo`, slug `piwigo`, provider `piwigo`.
   Bind the family group(s) so only they can use it.
4. Make groups named `piwigo-…` (e.g. `piwigo-family`, `piwigo-cousins`) and
   add people.
5. Keep the client ID/secret in OpenBao too, e.g.
   `bao kv put secret/piwigo/oidc client_id=… client_secret=…`. The plugin
   reads its settings from Piwigo's database, so they're entered on its admin
   page rather than pulled by an ExternalSecret.

### Piwigo (after this is merged and the pod has restarted)

1. *Admin > Plugins*: activate **OpenId Connect** (2.2.0).
2. Plugin settings:
   - Issuer URL `https://auth.joshgordon.app/application/o/piwigo/`
   - Client ID / secret from Authentik
   - Scopes `openid profile email piwigo`
   - Preferred username `preferred_username`
   - *Enable groups management* on, Groups claim `piwigo_groups`
   - **Save**, then *Test authorization code flow* (tests use saved settings).
3. Link your own account: from your profile, *Link my OpenID Connect
   account* (works for the webmaster), or *Create user with authorization
   code flow* and give it webmaster status.
4. Enable the authorization code flow. Local passwords then stop working; the
   plugin's *Allow webmasters to log in with their local password* option is
   the fallback (`identification.php?oidc_local=1`).
5. Per album: *Edit > Permissions*, private, allow the `piwigo-…` groups. To
   set permissions before anyone logs in, create the groups in Piwigo by hand
   with the same names.

Group changes in Authentik reach Piwigo at the user's next login.

While the gallery has no photos, Piwigo's "no photo yet" page takes over every
page for guests, the login page included. Add a photo first (or use that
page's "deactivate" link).

Lockout escape: create `plugins/OpenIdConnect/conf.php` on the volume from
the plugin's `conf.php.dist` with `'authorization_code_flow' => false,`
(`kubectl -n piwigo exec deploy/piwigo -- ...`). The init container keeps it.

If family should reach Piwigo from outside the LAN, a route on the external
gateway (`gateway.joshgordon.net/external` label on the namespace) is a
separate decision.

## Backups

Neither Longhorn volume has a recurring backup job here. If the trial sticks,
add one (or a `mariadb-dump` CronJob), since album structure, tags and
permissions live in the database.
