# flux-cd

GitOps repo for the **cobbler** homelab Kubernetes cluster. [Flux](https://fluxcd.io/)
watches `main` and applies everything under `clusters/cobbler/`. Infrastructure
that lives outside Kubernetes (OpenBao/Vault roles and policies) is managed with
Terraform. That Terraform also runs in-cluster, through
[tofu-controller](https://github.com/flux-iac/tofu-controller).

## Layout

```
clusters/cobbler/        everything Flux reconciles (one folder per app/component)
  flux-system/           Flux's own components + GitRepository/Kustomization (generated, don't edit)
terraform/
  environments/cobbler/  OpenBao config for this cluster (roles, Cloudflare secret engine)
  modules/               reusable modules (vault-k8s-app-role)
archive/                 old manifests from earlier clusters; nothing here is reconciled
renovate.json            Renovate config for chart/image updates
```

Flux's root `Kustomization` points at `./clusters/cobbler` with `prune: true`.
Every YAML file under that path is applied, unless a folder has its own
`kustomization.yaml` (e.g. `gatus/`, which generates its ConfigMap from
`config.yml`). Deleting a file from `main` removes the resource from the cluster.

## What runs on cobbler

| Area | Components |
|---|---|
| Networking | Cilium (CNI, L2 LB pools, Gateway API implementation), Gateway API CRDs, `internal` + `external` Gateways |
| Certificates | cert-manager, with Cloudflare DNS-01 using a short-lived token issued by OpenBao |
| Secrets | OpenBao (HA, raft), External Secrets Operator via the `openbao` ClusterSecretStore |
| Storage | Longhorn (backups to Cloudflare R2), local-path-provisioner |
| Databases | CloudNativePG (shared cluster + per-app clusters) |
| Security | CrowdSec + Envoy ext_authz bouncer, Kyverno, Authentik (SSO/LDAP), NetworkPolicies per app |
| Observability | Gatus (status checks), Grafana Alloy → Grafana Cloud, unifi-poller |
| Apps | NetBird, MeshCentral, Miniflux, mindwtr, Claude Code (Remote Control, read-only cluster access) |
| Legacy | `legacy-nginx`: a Service with no selector plus a hand-written EndpointSlice, so the gateway can reach the old nginx host outside the cluster (Home Assistant, Immich, Plex) |
| IaC | tofu-controller |

## Conventions

### Exposing a service

- **Internal only:** attach the `HTTPRoute` to `internal-gateway/internal`
  (`*.cobbler.gordns.net`).
- **Public:** attach it to `external-gateway/external`. The route's namespace
  must carry the label `gateway.joshgordon.net/external: "true"`, or the
  gateway won't accept it.
- A Kyverno policy (`kyverno/kyverno-policy-crowdsec-on-external-gateway.yml`)
  adds the CrowdSec `ExternalAuth` filter to every external route rule that
  doesn't already have one. To put Authentik in front of a route instead,
  write that filter on the route yourself. To exempt a whole route, label it
  `crowdsec.joshgordon.app/skip=true`. See `crowdsec/README.md`.

### Secrets

Don't commit plaintext secrets. Store the value in OpenBao (`secret/` KV v2)
and pull it in with an `ExternalSecret` that references the `openbao`
`ClusterSecretStore`. An app that talks to OpenBao directly gets its own role
from the `vault-k8s-app-role` Terraform module (see below).

### Network policies

Most apps ship with their own `*-netpol.yml` / `*-egress.yml`. When you add
an app, add its policies in the same folder.

### Image and chart versions

Renovate opens PRs for Helm charts, Flux sources, and container images.
To have Renovate track an image tag inside HelmRelease `values`, put this
comment on the line above `tag:`:

```yaml
# renovate: datasource=docker depName=ghcr.io/org/image
tag: "1.2.3"
```

Longhorn upgrades get one PR per minor version and are never automerged.
Merge them in order, and wait for each one to finish rolling out before
merging the next.

## Terraform

`terraform/` is **not** applied locally. The `Terraform` CR in
`clusters/cobbler/tofu-controller/terraform.yml` reconciles
`terraform/environments/cobbler` from this same Git source:

1. Commit and push the `.tf` change to `main`.
2. tofu-controller generates a plan.
3. A human reviews the plan and approves it by setting `spec.approvePlan` on
   the `Terraform` object to the pending plan id. `approvePlan` is empty by
   default, so nothing applies on its own.
4. Check that the change is live by reading the real state (`bao read …`,
   `kubectl get … -o yaml`). A merged commit alone doesn't mean it applied.

See [`terraform/README.md`](terraform/README.md) for how to approve a plan and
how to add an OpenBao role for a new app.

## Bootstrapping / manual steps

Some components need one-time manual setup that Flux can't do:

- **OpenBao:** init and unseal, PKI intermediate, Kubernetes auth, and the
  tofu-controller runner's identity. See
  [`clusters/cobbler/openbao/README.md`](clusters/cobbler/openbao/README.md).
- **CrowdSec:** rollout order and how to enable enforcement. See
  [`clusters/cobbler/crowdsec/README.md`](clusters/cobbler/crowdsec/README.md).
- **Flux itself:** `flux-system/` was generated by `flux bootstrap` and
  syncs from `ssh://git@github.com/joshgordon/flux-cd` (`main`). To upgrade
  Flux, re-run bootstrap rather than editing `gotk-*.yaml` by hand.

## Useful commands

```sh
flux get kustomizations
flux get helmreleases -A
flux reconcile kustomization flux-system --with-source
kubectl -n flux-system get tf/cobbler          # Terraform plan status
```
