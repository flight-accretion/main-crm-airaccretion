# Read-only production evidence collection

**Operator procedure for an approved production session.** Phase 2D did not run these commands on production. Use the approved read-only operator access and database role. Keep raw configuration, logs, environment and connection credentials on the host. Share reviewed projections only, with UTC timestamp and an environment label. Replace private host and volume names with consistent aliases when needed. If a probe cannot run within the approved access or could be expensive, record the gap and ask the responsible operator for the evidence.

Local verification passed Bash syntax checks for all four blocks and executed the PHP projection with local environment loading disabled. The read-only transaction and seven ledger/catalog queries passed on isolated QA PostgreSQL. Docker commands still require verification against the supported production versions and approved host access.

## Compose, runtime identity and mounts

Use Bash and the actual working directory, project, files, environment-file selection and profiles from the production launcher. This example assumes a single file. Adjust the Docker Compose argument array for the verified invocation before executing.

```bash
set -eu
set -o pipefail
: "${COMPOSE_DIR:?Verified Compose working directory required}"
: "${COMPOSE_FILE_PATH:?Verified Compose file required}"
: "${COMPOSE_PROJECT:?Verified project name required}"
cd -- "$COMPOSE_DIR"
dc=(docker compose --project-name "$COMPOSE_PROJECT" -f "$COMPOSE_FILE_PATH")
date -u +%FT%TZ
docker compose version
"${dc[@]}" config --quiet
command -v jq >/dev/null
"${dc[@]}" config --format json | jq '{
  project: .name,
  services: (.services | with_entries(.value |= {
    image, profiles,
    dependencies: ((.depends_on // {}) | keys),
    network_names: ((.networks // {}) | keys),
    mounts: [(.volumes // [])[] | select(type == "object") | {type, source, target, read_only}]
  })),
  volume_names: ((.volumes // {}) | keys),
  network_names: ((.networks // {}) | keys)
}'
"${dc[@]}" ps -a --format 'table {{.Service}}\t{{.Name}}\t{{.Image}}\t{{.State}}\t{{.Health}}'
for container in $("${dc[@]}" ps -q); do
  docker inspect --type container --format '{{.Name}} config_ref={{.Config.Image}} config_id={{.Image}} started={{.State.StartedAt}} restart_policy={{.HostConfig.RestartPolicy.Name}}' "$container"
  docker inspect --type container --format '{{.Name}}{{range .Mounts}}{{printf "\n  %s %s -> %s rw=%t" .Type .Source .Destination .RW}}{{end}}' "$container"
  image_id=$(docker inspect --type container --format '{{.Image}}' "$container")
  docker image inspect --format '{{.Id}} {{.Os}}/{{.Architecture}} digests={{json .RepoDigests}}' "$image_id"
  docker image inspect --format '{{with index .Config.Labels "org.opencontainers.image.revision"}}{{.}}{{end}}' "$image_id" |
    awk '/^[[:xdigit:]]{40}$/ { print "oci_revision=" $0; next } { print "oci_revision=unavailable" }'
done
```

Record the proven prior digest, platform and release asset directory. Retrieve matching registry/build provenance through the approved read-only registry UI. Review project-related nginx, Supervisor/systemd and cron configuration locally where applicable. Inspect raw configuration only in the approved operator session and share the selected facts below.

| Probe | Approved operator command or source | Return |
|---|---|---|
| Nginx/TLS/asset mapping | Read the verified main and included config files privately, for example `docker exec "$NGINX_CONTAINER" cat -- "$VERIFIED_NGINX_CONFIG"` for container nginx. Compare the latest start/reload record. Run `readlink -f -- "$VERIFIED_PUBLIC_ROOT"` and `findmnt -T "$VERIFIED_PUBLIC_ROOT" -o TARGET,SOURCE,FSTYPE` on the responsible host. | Ingress boundary, vhost/TLS role, upstream and port, document root, current asset revision and storage mount mapping. Omit headers, keys, certificate files and log bodies. |
| Worker and scheduler ownership | `docker top "$VERIFIED_CONTAINER" -eo pid,ppid,comm`; `systemctl list-units --type=service --state=running --no-legend --no-pager`; `systemctl list-timers --all --no-pager`. Review relevant `systemctl cat "$VERIFIED_UNIT"`, `crontab -l -u "$VERIFIED_USER"` and launcher definitions locally. | Count worker/scheduler replicas and launchers, sanitize queue names/flags, note timeout, retry, locking and heartbeat sources. Keep complete command lines, cron content and env assignments private. |
| Queue and heartbeat | Read approved telemetry dashboard for lag, reservations, failures and heartbeat. When the observed runtime provides the heartbeat file, `docker exec "$SCHEDULER_CONTAINER" stat -c '%y' "$HEARTBEAT_PATH"`. | Age/counts and alert thresholds, with observation time. No job payloads. |
| Volume identity | `docker volume inspect --format '{{.Name}} driver={{.Driver}} mountpoint={{.Mountpoint}}' "$VERIFIED_VOLUME"` for each relevant named volume. | Aliased volume ID, driver, mount location and owner. Omit volume options. |

## Backup configuration capacity and AES

After verifying the app working directory and supported Laravel config-loading mechanism, run this projection against each distinct application and backup runtime as applicable. It loads environment and effective config without registering application providers or running an Artisan job. It prints no credential values. Confirm absolute host/runtime paths independently where needed.

```bash
: "${RUNTIME_CONTAINER:?Verified container required}"
: "${APP_ROOT:?Verified application directory required}"
docker exec -i -w "$APP_ROOT" "$RUNTIME_CONTAINER" php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->bootstrapWith([
    Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
    Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
]);
$configuration = $app['config'];
$backup = $configuration->get('crm_backup', []);
$database = $configuration->get('database.connections.'.$configuration->get('database.default'), []);
$drive = $configuration->get('services.google_drive_backup', []);
$bools = [];
foreach (['enabled','include_env','include_storage','require_encryption','delete_local_after_upload'] as $key) {
    $bools[$key] = array_key_exists($key, $backup)
        ? filter_var($backup[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
        : null;
}
$present = static fn ($value) => is_string($value) && trim($value) !== '';
$supports = static fn (bool $encode) => class_exists(ZipArchive::class)
    && defined('ZipArchive::EM_AES_256')
    && method_exists(ZipArchive::class, 'isEncryptionMethodSupported')
    ? ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, $encode)
    : null;
echo json_encode([
    'php_version' => PHP_VERSION,
    'zip_extension' => extension_loaded('zip'),
    'zip_aes256_encrypt' => $supports(true),
    'zip_aes256_decrypt' => $supports(false),
    'backup_flags' => $bools,
    'backup_passphrase_configured' => $present($backup['encryption_password'] ?? null),
    'storage_folder_configured' => $present($drive['storage_folder_id'] ?? null),
    'database_folder_configured' => $present($drive['db_folder_id'] ?? null),
    'code_folder_configured' => $present($drive['code_folder_id'] ?? null),
    'database_driver' => $database['driver'] ?? null,
    'database_url_configured' => $present($database['url'] ?? null),
    'queue_backend' => $configuration->get('queue.default'),
    'cache_backend' => $configuration->get('cache.default'),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
PHP
```

Null capability means the probe cannot establish support. Confirm the configured dump executable with `<verified-pg-dump-executable> --version` in the backup runtime. If the app and scheduler are different containers, verify the runtime intended to encrypt and the runtime intended to restore.

```bash
: "${BACKUP_CONTAINER:?Verified backup container required}"
: "${DOCUMENT_ROOT:?Verified business document root required}"
: "${BACKUP_SCRATCH:?Verified existing scratch filesystem path required}"
docker exec "$BACKUP_CONTAINER" df -Pk -- "$DOCUMENT_ROOT" "$BACKUP_SCRATCH"
docker exec "$BACKUP_CONTAINER" df -Pi -- "$DOCUMENT_ROOT" "$BACKUP_SCRATCH"
# Run off peak after agreeing the bounded scan scope.
docker exec "$BACKUP_CONTAINER" du -skx -- "$DOCUMENT_ROOT"
# Use the confirmed log path for the runtime. Filter before sharing.
docker exec "$BACKUP_CONTAINER" grep -cFx 'CRM BACKUP SUCCESSFUL.' "$VERIFIED_BACKUP_LOG"
```

Repeat capacity checks for relevant external mounts, DB storage and staging restore storage. Report last successful verified run timestamp, age, encryption, files per archive, object bytes, retention and remaining quota using existing manifest and approved destination dashboard metadata. A log count gives neither recency nor coverage. Avoid downloading customer records during production evidence collection. Report storage and scratch paths as redacted aliases and flag any backup destinations or public/private documents outside the archive root. Never print `.env`, dump Docker environments, share raw manifests, or run a backup command for discovery.

## Database and ledger

Have the DBA identify the database reached by the application from the effective connection and server fingerprint. Use the same target through a preconfigured PostgreSQL service alias and read-only DB role. If PostgreSQL is absent or the ledger table/schema is customized, have the DBA adapt the queries first. Use an interactive client or trusted password file through the approved access. Keep service definitions and role/DB names private when required.

```bash
: "${VERIFIED_READONLY_PG_SERVICE:?DBA-approved read-only service alias required}"
psql -X -w -v ON_ERROR_STOP=1 "service=$VERIFIED_READONLY_PG_SERVICE" <<'SQL'
BEGIN READ ONLY;
SET LOCAL statement_timeout = '15s';
SET LOCAL lock_timeout = '2s';
SELECT current_setting('server_version') AS server_version,
       current_database() AS database_name, current_schema() AS default_schema,
       current_user AS observed_role, pg_is_in_recovery() AS replica,
       current_setting('transaction_read_only') AS tx_read_only;
SELECT migration, batch FROM migrations ORDER BY batch, id;
SELECT table_name, column_name, data_type, is_nullable, column_default
  FROM information_schema.columns
 WHERE table_schema = current_schema() AND (table_name, column_name) IN
   (('vendors','status'),('lead_passengers','name'),('whatsapp_conversations','channel'));
SELECT indexname, indexdef FROM pg_indexes
 WHERE schemaname = current_schema() AND tablename = 'whatsapp_conversations' ORDER BY indexname;
SELECT to_regclass('customer_payment_reversals') AS reversals,
       to_regclass('invoice_versions') AS invoice_versions,
       to_regclass('operations_whatsapp_reply_attempts') AS reply_attempts;
SELECT table_name.relname, constraint_row.conname, pg_get_constraintdef(constraint_row.oid) AS definition
  FROM pg_constraint constraint_row JOIN pg_class table_name ON table_name.oid = constraint_row.conrelid
  JOIN pg_namespace n ON n.oid = table_name.relnamespace
 WHERE n.nspname = current_schema() AND table_name.relname IN
   ('whatsapp_conversations','customer_payment_reversals','invoice_versions','operations_whatsapp_reply_attempts')
 ORDER BY table_name.relname, constraint_row.conname;
SELECT c.relname AS table_name, t.tgname, t.tgenabled, pg_get_triggerdef(t.oid) AS definition
  FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
  JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE n.nspname = current_schema() AND NOT t.tgisinternal AND t.tgname LIKE 'crm_%'
 ORDER BY c.relname, t.tgname;
ROLLBACK;
SQL
```

Record database location as Compose, external host or managed service, with an internal target ID and replica freshness if a replica is used. Use the database service's capacity telemetry or, with DBA approval, `SELECT pg_database_size(current_database()) AS database_bytes;` inside the same bounded read-only transaction. Cross-check DB mounts and tool compatibility before selecting a release backup procedure. The direct ledger query allows pending-candidate comparisons independently of which migration files are present in the deployed image. [Comparison and acceptance](migration-ledger.md#ledger-comparison-and-acceptance)
