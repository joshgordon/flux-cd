# Push ingest hosts

`ingest.yml` sets up a host to push its metrics and logs into
VictoriaMetrics / VictoriaLogs through the ingest vmauth
(`https://ingest.cobbler.gordns.net`, see
`clusters/cobbler/monitoring/ingest.yml`).

For each host it:

1. **Creates its password**, unless OpenBao already has one: a random token
   stored with `bao kv patch` (never `put`) under the host's name in
   `secret/monitoring/ingest`, and nudges the `ingest-tokens` ExternalSecret
   to sync it.
2. **Writes `clusters/cobbler/monitoring/ingest-hosts/<host>.yml`**: the
   host's VMUser (write-only, everything stamped `host=<host>`) and its
   `IngestHostSilent` alert. You commit and push this.
3. **Installs and configures Grafana Alloy** on the host (Debian/Proxmox or
   RHEL/Fedora): host metrics (`integrations/unix`), Alloy's own metrics
   (`integrations/self`), the systemd journal, plus any extra scrapes. Every
   series gets `instance=<host>`.

The password goes from OpenBao to `/etc/alloy/ingest-password` on the host
and never into the repo or the terminal.

## Running it

Needs `bao` logged in (`BAO_ADDR` set), and `kubectl` pointed at the cluster
for the secret sync (optional; without it the sync takes up to 5 minutes).

```sh
cd ansible
ansible-playbook ingest.yml --limit <host> --check --diff   # preview
ansible-playbook ingest.yml --limit <host>
git add ../clusters/cobbler/monitoring/ingest-hosts/<host>.yml
git commit -m "monitoring: ingest user for <host>" && git push
```

Until that push lands, vmauth rejects the host's pushes with 401 and Alloy
retries; nothing is lost beyond Alloy's buffer.

## Adding a host

Add it under `ingest` in `inventory.yml`, and give it a
`host_vars/<host>.yml` if it needs more than the defaults:

```yaml
ingest_scrapes:            # local Prometheus endpoints to push
  - job: ipmi
    address: localhost:9290
    metrics_path: /metrics # optional
    interval: 60s          # optional
ingest_smartmon: true      # Debian: SMART, NVMe and apt metrics via textfile collectors
ingest_pve: true           # Proxmox VE: per-guest, storage and backup metrics (job pve)
ingest_journal: true       # default
ingest_extra_config: |     # raw Alloy config, appended
  ...
```

`ingest_pve` installs prometheus-pve-exporter in a venv on the host, bound
to 127.0.0.1, and creates a read-only `monitoring@pve` user (PVEAuditor) with
an API token. The token is generated on the host and stored only there
(`/etc/prometheus-pve-exporter/token`, root-only); to rotate it, delete that
file and rerun.

All the options and their defaults are in
`roles/ingest_host/defaults/main.yml`.

The Alloy config on the host is fully managed: local edits are overwritten on
the next run. Home Assistant pushes through its Alloy add-on instead, so it
isn't in the inventory; its manifest in `ingest-hosts/` is maintained by hand.
