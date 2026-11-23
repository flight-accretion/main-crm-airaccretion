# 03 · Proposed safe deployment and rollback sequence

**Status: proposal only. It must be adapted to the real Compose file ([08](08-production-information-required.md)) and rehearsed in an isolated staging environment before use. The workflow has not been changed.**

## Principles

- One immutable image, identified by **digest**, for web, workers and scheduler.
- Deploys are triggered manually from a protected GitHub environment with an approver, not on every push to `main`.
- **Expand-then-switch:** schema changes are applied **before** the candidate receives traffic, and only migrations proven compatible with the current release are allowed in the same deploy.
- Writes are paused during migration (maintenance mode), so the backup point is known.
- The previous release (image digest **and** assets) stays intact until the candidate passes health checks.
- **The database is never rolled back by `migrate:rollback`.** Recovery is either application-only rollback (schema stays) or an approved restore.

## Sequence

| Step | Action | Gate (stop on failure) |
|---|---|---|
| A. CI | Run the full test suite (SQLite and the isolated PostgreSQL suite) on the exact commit. Build the image with pinned base digests, push it, and record `IMAGE_DIGEST`. Do not move `latest`. | All tests pass; digest recorded. |
| B. Preflight (read-only) | On the host: record the current running image digest per service, `docker compose config` hash, current `public/` checksum, and migration status. Run the read-only financial preflight queries ([04](04-backup-restore-rehearsal-plan.md) §5). | Pending migrations equal the expected list; no unexpected schema drift. |
| C. Stage candidate assets | Extract `public/` from the candidate digest into `releases/<sha>/public` **without** touching the active `public/`. | Asset checksum recorded. |
| D. Freeze writes | `php artisan down` with a secret bypass, using the **current** release. Stop the scheduler service. Let workers finish (`queue:restart`, wait for the queue to drain or a timeout), then stop them. | Queue empty or remaining jobs listed; scheduler stopped. |
| E. Backup | `pg_dump -Fc` of the production database, plus a checksummed archive of `storage/` (receipts, invoice PDFs and versions), copied off-host, encrypted. Verify with `pg_restore --list` and checksums. | Backup verified; location and hashes recorded. Record the write-cutoff timestamp (this is the RPO point). |
| F. Migrate | Run a **one-off container** from the candidate digest: `php artisan migrate --force` (with `--pretend` logged first). Web and old containers are still the previous release, in maintenance mode. | Migration succeeds; `migrate:status` shows no pending migrations. |
| G. Start candidate (no traffic) | Start the candidate web container alongside the old one (or recreate it while still in maintenance mode). Run `config:cache`, `route:cache` and `view:cache` in the **image build or container entrypoint**, not via `docker exec` on one container. | PHP-FPM up; `php artisan about` and a read-only database query succeed. |
| H. Health checks | Through nginx with the bypass cookie: login page, `/admin/dashboard` as a QA user, one read-only API, the invoice list, and static assets from `releases/<sha>/public`. Run `crm:production-safety-check`, `queue:health` and `crm:scheduler-health`. | All checks return the expected status; no new errors in the logs. |
| I. Switch | Atomically point the active `public` symlink at `releases/<sha>/public`, reload nginx after `nginx -t`, and run `php artisan up`. | Smoke tests pass after the switch. |
| J. Start background | Start workers from the candidate digest, then **exactly one** scheduler. Confirm the heartbeat and that no second scheduler exists (host crontab and containers). | Heartbeat seen; one scheduler. |
| K. Record | Write a release record: SHA, digest, previous digest, asset checksums, backup location and hashes, migration list, timings. Only now tag the digest as `latest`. | Record stored. |

## Rollback decision

| Failure point | Action |
|---|---|
| A-C | Nothing changed. Stop. |
| D-E | Run `php artisan up` on the current release and restart its workers and scheduler. No data risk. |
| F (migration failed) | Stay in maintenance mode. Inspect: if the failed migration ran in a transaction and left no partial change, bring the old release up. If it left a partial schema, **restore from the backup taken in step E** (writes were frozen, so the data-loss window is zero). |
| G-H (candidate unhealthy, schema already migrated) | Keep traffic on the old assets and old containers. **Old code on the new schema is acceptable for 3 of 4 migrations**; the channel migration needs a staging rehearsal to prove the old Sales inbox works. If proven, run the old release and fix forward. If not proven, restore from step E (zero-loss while frozen). |
| After I/J (problems found after writes resumed) | **Application-only rollback** to the previous digest and assets, if compatibility has been proven. A restore now **loses every write since the switch**: it needs an owner decision, the write-cutoff record, and a plan to re-enter or replay the lost transactions. |

**When a database restore is unsafe:** after writes resume on the new schema (new payments, reversals, invoice versions, WhatsApp messages). Any restore then discards real financial events. Prefer fixing forward unless the data itself is corrupted.

## What must exist before this can be implemented

1. The real `docker-compose.prod.yml` and nginx host configuration, plus the scheduler and worker topology.
2. A staging host with the same Compose topology, restored from a production backup, with outbound providers disabled ([04](04-backup-restore-rehearsal-plan.md) §3).
3. A rehearsal of the full sequence, including both rollback branches, with recorded timings.
