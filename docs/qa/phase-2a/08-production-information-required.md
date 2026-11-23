# 08 · Exact production information still required

No production access was available to this audit. An authorized operator should run the commands below **on the production host, read-only**, review the output for secrets before sharing it, and send only the redacted results.

All commands are read-only. None restarts, pulls, migrates or writes application data.

```sh
cd /root/main-crm

# 1. Deployed release identity
docker compose -f docker-compose.prod.yml ps --format 'table {{.Service}}\t{{.Name}}\t{{.Image}}\t{{.Status}}'
docker inspect --format '{{.Name}} image={{.Image}} created={{.Created}} restart={{.HostConfig.RestartPolicy.Name}}' $(docker compose -f docker-compose.prod.yml ps -q)
docker images --digests --format '{{.Repository}}:{{.Tag}} {{.ID}} {{.Digest}} {{.CreatedAt}}' | grep main-crm
#   -> the SHA tag whose image ID equals the running app image ID is the deployed commit

# 2. Effective Compose configuration, secrets redacted
docker compose -f docker-compose.prod.yml config --no-interpolate \
  | sed -E 's/((PASS|SECRET|TOKEN|KEY|PWD|AUTH)[A-Z_]*["]?[:=][ ]*).*/\1<redacted>/I'

# 3. Process commands (web, worker, scheduler) and mounts
docker inspect --format '{{.Name}} cmd={{json .Config.Cmd}} entry={{json .Config.Entrypoint}}' $(docker compose -f docker-compose.prod.yml ps -q)
docker inspect --format '{{.Name}} {{range .Mounts}}{{.Type}}:{{.Source}}->{{.Destination}}({{if .RW}}rw{{else}}ro{{end}}) {{end}}' $(docker compose -f docker-compose.prod.yml ps -q)
docker volume ls
crontab -l 2>/dev/null; ls /etc/cron.d 2>/dev/null; systemctl list-units --type=service --no-pager | grep -Ei 'nginx|php|postgres|supervisor|queue|schedule'

# 4. Nginx on the host (if any) and TLS
nginx -T 2>/dev/null | grep -Ev 'ssl_certificate_key' | head -200

# 5. Database topology and version (no data read)
docker compose -f docker-compose.prod.yml exec -T app php artisan about --only=environment,drivers
docker compose -f docker-compose.prod.yml exec -T app php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $c=config("database.connections.".config("database.default")); echo $c["driver"]," host=",$c["host"]," port=",$c["port"],PHP_EOL;'
docker compose -f docker-compose.prod.yml exec -T app php artisan db:show 2>/dev/null || true   # Laravel 8 may not have db:show

# 6. Migration ledger
docker compose -f docker-compose.prod.yml exec -T app php artisan migrate:status

# 7. Queue, scheduler and backup health
docker compose -f docker-compose.prod.yml exec -T app php artisan queue:health
docker compose -f docker-compose.prod.yml exec -T app php artisan crm:scheduler-health
docker compose -f docker-compose.prod.yml exec -T app php artisan schedule:list
docker compose -f docker-compose.prod.yml exec -T app sh -c 'tail -n 50 storage/logs/crm-backup.log 2>/dev/null; ls -la .env 2>/dev/null && echo ".env FILE PRESENT IN CONTAINER" || echo "no .env file in container"'
docker compose -f docker-compose.prod.yml exec -T app sh -c 'printenv | grep -E "^(QUEUE_CONNECTION|CACHE_DRIVER|SESSION_DRIVER|CRM_BACKUP_ENABLED|CRM_BACKUP_INCLUDE_ENV|APP_ENV|APP_DEBUG)="'

# 8. Assets and storage
ls -la app-code/public | head; stat -c '%U:%G %a %n' app-code/public app-code/public/storage
df -h; docker system df

# 9. External callers of the Sales send API (path and source IP only; no bodies)
grep -h 'POST /api/whatcrm/send-message' /var/log/nginx/access.log* 2>/dev/null | awk '{print $1, $9}' | sort | uniq -c | sort -rn | head
```

Read-only database preflight (financial anomaly and integrity counts): run the SQL block in [04](04-backup-restore-rehearsal-plan.md) §5 through `psql` inside `BEGIN; SET TRANSACTION READ ONLY; … ROLLBACK;`.

## What each answer unlocks

| Question | Needed for |
|---|---|
| Is PostgreSQL a Compose service, and on which volume? | Whether `up --force-recreate` restarts the database; backup command; restore target |
| Which services run workers and the scheduler, and how many? | Drain, stop and start order; duplicate-scheduler risk |
| How is `.env` loaded, and is a `.env` file inside the container? | Secrets exposure in backups (`CRM_BACKUP_INCLUDE_ENV`) |
| Running image ID vs SHA tags | Exact deployed commit; diff from the candidate; rollback target |
| `migrate:status` | Which of the 4 candidate migrations are pending |
| Host nginx and TLS | Where to switch assets atomically; health-check URL |
| `crm-backup.log` | Whether the daily backup actually runs and uploads |
| Access log callers | Who is affected by window-closed 422s |
| Docker Hub repository visibility (owner to check in Docker Hub) | Exposure of the image, including the tracked data file |
| Staging host availability | Where the rehearsal in [03](03-safe-deployment-and-rollback-sequence.md) and [04](04-backup-restore-rehearsal-plan.md) can run |
