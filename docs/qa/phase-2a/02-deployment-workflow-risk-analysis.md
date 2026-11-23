# 02 · Deployment workflow risk analysis

Source: [.github/workflows/deploy.yml](../../../.github/workflows/deploy.yml) as it exists in the working tree (candidate). Differences from the baseline commit `15eda77a` are noted.

## Stages as they run today

| # | Stage | Lines | Risk |
|---|---|---|---|
| 0 | Trigger: any push to `main`; concurrency group `main-crm-production` (candidate adds it) | 3-9 | A push **is** a production deployment. No manual approval, no protected environment, no test job. |
| 1 | Build with `COPY . .`, push tags `latest` and `<sha>` | 12-31 | No tests. Unpinned base images. Tracked stray files and possible customer data shipped in the image. `latest` is mutable. |
| 2 | `scp` the `nginx/` folder to `/root/main-crm/app-code` | 42-49 | The nginx config on the host is overwritten before the release is known to be good. Whether nginx reloads it is unknown. |
| 3 | SSH: `set -eu`, require `.env`, validate Compose, require it to reference `<repo>:latest` (candidate) | 58-67 | Good fail-fast checks. |
| 4 | Pull `<repo>:<sha>`, retag as `latest` (candidate; baseline pulled `latest`) | 68-69 | `latest` now points at the candidate **before** it is proven. Any container restart (OOM, host reboot, `docker compose up`) starts the candidate even if the deploy later fails. |
| 5 | `rm -rf app-code/public`, then copy `public/` from the image | 72-76 | **Old assets deleted before the new release runs.** During the copy, nginx serves a missing or partial `public/`. If the copy fails, the site has no assets and old containers serve pages referencing missing files. |
| 6 | Recreate the `storage` symlink | 81 | Fine. |
| 7 | `docker compose up -d --force-recreate --pull never` | 83 | **All services (web, workers, scheduler, possibly the database container) restart on new code against the OLD schema.** New code can read the 4 missing tables (e.g. `invoice_versions`, `customer_payment_reversals`). Workers can consume jobs and the scheduler can fire jobs. If the database is a Compose service, it is restarted too (unverified). |
| 8 | `sleep 8` | 84 | Arbitrary. No readiness check. |
| 9 | `php artisan migrate --force` inside the running app container | 85 | Migrations run **after** traffic. No backup before it. If one migration fails half-way, the new code is already live on a partially migrated schema, and the workflow stops (`set -eu`) with no recovery. Two migrations refuse `down()` when history exists, so rollback by migration is not available. |
| 10 | `config:cache`, `route:cache`, `view:cache` inside the container | 86-88 | Caches live only in that container and are lost on the next restart. Other containers (workers, scheduler) are not cached. Until this step, requests run with uncached config. |
| 11 | `storage:link` | 89 | Fine. |
| — | No health check, no smoke test, no queue or scheduler verification | — | A broken release is reported as a successful deploy. |
| — | No rollback | — | The previous asset copy no longer exists. The previous image tag is not recorded. |

## Confirmed risks (from the owner's list)

| Risk | Confirmed? | Where |
|---|---|---|
| Old assets removed before safe replacement | **Yes** | line 74 |
| New containers start before migrations | **Yes** | lines 83-85 |
| New code may read missing tables | **Yes**, for the 4 new migrations | 01 item 10 |
| Backup verification absent | **Yes** | no step |
| Health-check acceptance absent | **Yes** | no step; no Docker `HEALTHCHECK` |
| Automatic rollback absent | **Yes** | no step |
| Push to `main` triggers deployment | **Yes** | line 3-5 |

## Additional risks found

1. **`latest` is retagged before verification** (stage 4). This is a new risk in the candidate: a host restart after a failed deploy starts the failed release.
2. **The database container, if it is in the same Compose file, is force-recreated on every deploy.** This must be verified first.
3. **Workers and scheduler are not drained.** Jobs in flight during stage 7 are killed, and jobs dispatched by old code are consumed by new code.
4. **There is no maintenance window or write freeze.** Payments, vouchers and invoices can be written while the schema changes.
5. **There is no test gate in CI.** The local suites (1,060 tests) are never run by the pipeline.
6. **The SSH user appears to be root** (`/root/main-crm`). The deploy key has full host control.
7. **The rollback documentation is wrong for this deployment type** ([deployment-rollback-checklist.md](../../deployment-rollback-checklist.md) uses `git pull`).

## Migration compatibility of the 4 candidate migrations

| Migration | Old code on new schema | New code on old schema | `down()` |
|---|---|---|---|
| `add_channel_to_whatsapp_conversations`: adds `channel` (default `sales`); replaces the global unique `contact_id` with unique (`contact_id`, `channel`) | Old Sales code works with the default value. After Operations conversations exist, old code that looks up a conversation by contact only may pick an Operations conversation (Codex finding; needs rehearsal). | **Breaks:** queries filter on `channel`. | Drops the column. Refuses if Operations history exists (Codex rehearsal). |
| `create_customer_payment_reversals`: new table and **triggers** blocking deletion of leads/follow-ups with financial history and edits to reversed payments | Mostly compatible. Old deletion paths would now get database errors (safer, but visible errors). | **Breaks:** reversal-aware reads. | Refuses when reversal history exists. |
| `create_invoice_versions_table` | Compatible (ignored). | **Breaks:** invoice generation and download. | Refuses when versions exist. |
| `create_operations_whatsapp_reply_attempts` | Compatible (ignored). | **Breaks:** Operations replies. | Refuses when reservations exist. |

Conclusion: the new code needs the new schema first. Once these migrations run and new data is written, an **application-only** rollback to the old image is acceptable for three of them, but the channel change needs a rehearsal first. **Database rollback by `migrate:rollback` is not a recovery path**; a restore is.

Do not rewrite the workflow until the Compose topology ([08](08-production-information-required.md)) is known.
