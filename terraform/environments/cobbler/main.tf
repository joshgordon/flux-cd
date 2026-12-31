# Placeholder KV paths - narrow these once it's clear which secrets
# external-secrets actually needs to read from OpenBao.
module "external_secrets_vault_role" {
  source = "../../modules/vault-k8s-app-role"

  app_name  = "external-secrets"
  namespace = "external-secrets"
  # Not "external-secrets" - see the comment in
  # clusters/cobbler/external-secrets/vault-secret-store.yml.
  service_account_name = "external-secrets-external-secrets"

  policy_rules = [
    {
      path         = "secret/data/external-secrets/*"
      capabilities = ["read"]
    },
    {
      path         = "secret/metadata/external-secrets/*"
      capabilities = ["read", "list"]
    },
  ]
}

# Backs the OpenBao agent injector annotations on the Grafana pod (see
# clusters/cobbler/monitoring/victoria-metrics.yml). Grafana reads its admin
# password and Authentik OIDC client credentials from files the injector
# writes, so they never become Kubernetes Secrets.
module "grafana_vault_role" {
  source = "../../modules/vault-k8s-app-role"

  app_name  = "grafana"
  namespace = "monitoring"

  policy_rules = [
    {
      path         = "secret/data/monitoring/grafana"
      capabilities = ["read"]
    },
  ]
}

# Backs the OpenBao agent injector on the UnPoller pod (see
# clusters/cobbler/monitoring/unpoller.yml), which renders its whole up.conf -
# UniFi console API keys included - from this path.
module "unpoller_vault_role" {
  source = "../../modules/vault-k8s-app-role"

  app_name  = "unpoller"
  namespace = "monitoring"

  policy_rules = [
    {
      path         = "secret/data/monitoring/unpoller"
      capabilities = ["read"]
    },
  ]
}

# The monitoring namespace's own External Secrets SecretStore (see
# clusters/cobbler/monitoring/secrets.yml). Scoped to just the secrets the
# stack needs as Kubernetes Secrets, so they survive OpenBao being sealed:
#   alertmanager - Slack webhook
#   ingest       - per-host static bearer tokens for hosts that push metrics
#                  and logs in through vmauth (Home Assistant, Frigate, 730xd)
module "monitoring_secret_store_vault_role" {
  source = "../../modules/vault-k8s-app-role"

  app_name  = "monitoring-secret-store"
  namespace = "monitoring"

  policy_rules = [
    {
      path         = "secret/data/monitoring/alertmanager"
      capabilities = ["read"]
    },
    {
      path         = "secret/data/monitoring/ingest"
      capabilities = ["read"]
    },
  ]
}

# Backs the OpenBao agent injector on the dev Authentik's server and worker
# pods (see clusters/cobbler/authentik-dev), which read their secret key and
# database password from these paths.
module "authentik_dev_vault_role" {
  source = "../../modules/vault-k8s-app-role"

  app_name  = "authentik-dev"
  namespace = "authentik-dev"

  policy_rules = [
    {
      path         = "secret/data/authentik-dev/conf"
      capabilities = ["read"]
    },
    {
      path         = "secret/data/external-secrets/db/authentik-dev"
      capabilities = ["read"]
    },
  ]
}

# Backs the OpenBao agent injector on the IPMaze pod (see
# clusters/cobbler/ipmaze), which reads its session key and database
# credentials from these paths.
module "ipmaze_vault_role" {
  source = "../../modules/vault-k8s-app-role"

  app_name  = "ipmaze"
  namespace = "ipmaze"

  policy_rules = [
    {
      path         = "secret/data/ipmaze/conf"
      capabilities = ["read"]
    },
    {
      path         = "secret/data/external-secrets/db/ipmaze"
      capabilities = ["read"]
    },
  ]
}
