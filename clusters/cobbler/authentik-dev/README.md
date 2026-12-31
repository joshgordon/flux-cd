# authentik-dev

A disposable Authentik for trying things out, at
<https://auth-dev.cobbler.gordns.net> (internal gateway only). It shares
nothing with the real one in `../authentik` except the Helm repository: it has
its own secret key, media volume and OpenBao role, and its database
(`authentik-dev`) is on the shared CNPG cluster.

## First run

1. Create the secret key and the database credentials:

   ```
   bao kv put secret/authentik-dev/conf secret_key="$(openssl rand -base64 60 | tr -d '\n')"
   bao kv put secret/external-secrets/db/authentik-dev \
     username=authentik-dev password="$(openssl rand -base64 32 | tr -d '/+=')"
   ```

2. Approve the Terraform plan that adds `authentik-dev-role` (see
   `terraform/README.md`). Until then the pods wait in `vault-agent-init`.
3. Set the `akadmin` password at
   <https://auth-dev.cobbler.gordns.net/if/flow/initial-setup/>. Do this soon
   after it comes up: until then, anyone who can reach the page can claim it.

## Removing it

Delete this folder and the `authentik_dev_vault_role` module in
`terraform/environments/cobbler/main.tf`. The database and role are kept when
their manifests go, so drop them by hand on the shared cluster's primary:

```
DROP DATABASE "authentik-dev";
DROP ROLE "authentik-dev";
```

Then delete both secrets:

```
bao kv metadata delete secret/authentik-dev/conf
bao kv metadata delete secret/external-secrets/db/authentik-dev
```
