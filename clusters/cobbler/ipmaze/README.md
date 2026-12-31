# ipmaze

[IPMaze](https://github.com/amaze-labs/IPMaze), IP address management, at
<https://ipmaze.cobbler.gordns.net> (internal gateway only). All its data is
in the `ipmaze` database on the shared CNPG cluster; the pod has no volume.

## First run

1. Create the session key and the database credentials. The database password
   goes into a URL, so keep it to letters and digits:

   ```
   bao kv put secret/ipmaze/conf secret_key="$(openssl rand -hex 32)"
   bao kv put secret/external-secrets/db/ipmaze \
     username=ipmaze password="$(openssl rand -hex 32)"
   ```

2. Approve the Terraform plan that adds `ipmaze-role` (see
   `terraform/README.md`). Until then the pod waits in `vault-agent-init`.
3. Register an account at <https://ipmaze.cobbler.gordns.net>. There is no
   default user.
4. Set `REGISTRATION_ENABLED` to `"false"` in `ipmaze.yml`. Until then, anyone
   who can reach the page can create an account.

## Upgrades

Migrations run at startup, and an older release won't start on a database a
newer one has migrated. Going back means restoring the database.
