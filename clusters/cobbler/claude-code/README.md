# claude-code

Claude Code running `claude remote-control` in the cluster, so sessions can
be started on it from claude.ai/code or the Claude app (**cobbler** in the
environment picker). First step toward having it look into alerts.

- `claude-code.yml`: Namespace (PSA `restricted`), 5Gi Longhorn PVC for
  `$HOME`, Deployment. The image is built by
  [joshgordon/claude-code-pod](https://github.com/joshgordon/claude-code-pod).
- `claude-code-rbac.yml`: ServiceAccount bound to `view` (no Secrets, no
  exec), plus read-only extras: nodes, PVs, storage classes, CRDs, metrics,
  and the Flux, Cilium, Longhorn, CNPG, cert-manager, Gateway API and ESO
  objects.
- `claude-code-netpol.yml`: no ingress; egress only to cluster DNS, the
  apiserver on 6443, `api.anthropic.com`, `claude.ai`,
  `platform.claude.com` on 443, and read-only metrics queries (a few GET
  paths) to vmsingle on 8428. No LAN, no other pods, no general internet.

It goes down with the cluster, so it is not break-glass access.

## One-time sign-in

Remote Control needs a real claude.ai sign-in: a `claude setup-token` /
`CLAUDE_CODE_OAUTH_TOKEN` token can't start it, and API keys aren't
supported. The sign-in is saved on the PVC and survives restarts. Until
it's done, the pod waits and its log says what's missing.

```
kubectl -n claude-code exec -it deploy/claude-code -- bash
claude auth login          # prints a URL: open it on your laptop, sign in, paste the code back
cd ~/workspace && claude   # accept the "trust this folder" prompt, then /exit
touch ~/.claude-pod-ready
exit
```

Within a few seconds `kubectl -n claude-code logs deploy/claude-code` shows
`starting: claude remote-control ...`. Trust has to be for `~/workspace`,
not `~`: Claude Code never saves trust for the home directory.

The container has no terminal, so the server never waits on a keypress.
If it exits instead (for example `Workspace not trusted`), repeat the
`claude` step above in `~/workspace` and accept the trust prompt.

To check that it comes back on its own, run
`kubectl -n claude-code rollout restart deploy/claude-code` and watch the
computer reappear in claude.ai/code without attaching.

## Test

1. In claude.ai/code (or the Code tab in the Claude app), pick **cobbler**
   under Remote Control and start a session.
2. Have it run:
   - `kubectl get nodes`, `kubectl -n flux-system get kustomizations`: work
   - `kubectl auth can-i get secrets -A`: `no`
   - `kubectl auth can-i create pods -n default`: `no`
   - `curl -m 5 https://example.com`: times out
   - `curl -m 5 -k https://10.3.14.6:10250`: times out (kubelet)
3. If something expected is dropped:
   `hubble observe -n claude-code --verdict DROPPED --last 20`. If the
   apiserver shows up as an identity other than `kube-apiserver` or
   `remote-node`, add it to that rule.

Sessions start in the default permission mode, so commands wait for an OK
from the phone or browser. Add `--permission-mode` to `args` to change it.

## Not confirmed

- **Read-only root filesystem:** Claude Code should only write under
  `$HOME` and `/tmp`. If it fails writing elsewhere, mount an `emptyDir`
  there or turn `readOnlyRootFilesystem` off.
- **Egress hosts** come from Claude Code's network requirements page, not
  from watching its traffic. Remote Control is documented as running over
  the Anthropic API.
- **Telemetry** to Datadog is blocked rather than turned off with
  `DISABLE_TELEMETRY`, because that variable also stops feature-flag
  fetching, which Remote Control can depend on.

## Later: alerts

Metrics can be queried already. Investigating alerts will also need read
access to logs: an egress rule to the log query service in `monitoring`.
The alert hook itself (Alertmanager webhook to a headless `claude -p` run)
is a separate piece.
