# authentik-dev

A disposable Authentik for trying things out, at
<https://auth-dev.cobbler.gordns.net> (internal gateway only). It shares
nothing with the real one in `../authentik` except the Helm repository: it has
its own database, secret key, media volume and OpenBao role. The database is a
single instance with no backups.

## First run

1. Create the secret key:

   ```
   bao kv put secret/authentik-dev/conf secret_key="$(openssl rand -base64 60 | tr -d '\n')"
   ```

2. Approve the Terraform plan that adds `authentik-dev-role` (see
   `terraform/README.md`). Until then the pods wait in `vault-agent-init`.
3. Set the `akadmin` password at
   <https://auth-dev.cobbler.gordns.net/if/flow/initial-setup/>. Do this soon
   after it comes up: until then, anyone who can reach the page can claim it.

## Removing it

Delete this folder and the `authentik_dev_vault_role` module in
`terraform/environments/cobbler/main.tf`, then
`bao kv metadata delete secret/authentik-dev/conf`.
