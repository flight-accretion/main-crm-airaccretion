# 07 · Production release readiness

**Not ready for deployment approval.** Static evidence only; no Docker, production host, production database or provider was accessed.

## Release identity

| Item | Status |
|---|---|
| Candidate | Uncommitted working tree on `15eda77a` (live GitHub `main` is also `15eda77a`) |
| Production release SHA / image digest | **NOT VERIFIED** |
| Auto-deploy trigger | Any push to `main` runs [deploy.yml](../../../.github/workflows/deploy.yml). A push is therefore a production deployment |

## Deploy workflow (as it would run today)

From [deploy.yml:57-90](../../../.github/workflows/deploy.yml#L57-L90):

1. `set -eu`; require `.env`; validate `docker-compose.prod.yml` and that it references `…/main-crm:latest`.
2. Pull the SHA-tagged image and retag it as mutable `latest`.
3. **`rm -rf app-code/public`** and copy the new image's `public/` (line 74) — old assets are gone before the new app is up.
4. **`docker compose … up -d --force-recreate`** (line 83) — new containers take traffic.
5. **`sleep 8`, then `php artisan migrate --force`** (lines 84-85) — schema changes after traffic starts.
6. Config/route/view cache, storage link.

Local improvements over baseline: concurrency group, `set -eu`, SHA-pinned pull, Compose config validation, `--pull never`, image prune removed.

| Gate | Status | Evidence |
|---|---|---|
| Migrate before traffic | **FAIL — blocker** | Steps 4-5 |
| Fresh verified backup before migrations | **FAIL — blocker** | No backup step. `crm:backup-daily` exists ([BackupCrm.php](../../../app/Console/Commands/BackupCrm.php), scheduled in `app/Console/Kernel.php`) but is not a release gate; no restore rehearsal evidence |
| Health gate before switching | **FAIL** | No post-deploy check; Dockerfile has no `HEALTHCHECK` (PHP-FPM 8.2, port 9000) |
| Rollback | **FAIL** | No previous digest/assets recorded; `latest` is mutable; old assets already deleted at step 3 |
| Workers and scheduler | NOT VERIFIED | `crm:scheduler-heartbeat` and `queue:health` exist; production queue workers, singleton scheduler and restart/drain unknown |
| Production Compose topology | **NOT VERIFIED — blocker** | `docker-compose.prod.yml` is on the server only |
| Old/new schema compatibility | NOT VERIFIED | Channel uniqueness change needs a rehearsal before app-only rollback |
| Provider acceptance (Sales WhatCRM, Operations WhatCRM, MSG91) | NOT VERIFIED | Mocked tests only; Sales window behaviour change pending decision |

## Tests on the final candidate (this audit)

| Run | Tests | Assertions | Failures | Skipped |
|---|---:|---:|---:|---:|
| Full suite, default SQLite bootstrap (`phpunit`) | 1,047 | 4,972 | 6 | 202 (PostgreSQL-only suites) |
| Full suite with isolated QA PostgreSQL (`CRM_WAVE1_QA_ROOT=…`) | 1,047 | 8,929 | 6 | 0 |

The six failures are identical in both runs: `InstagramLeadApiTest` (1), `PhaseOneLeadSourceFlowTest` (2), `RepairUnassignedNaLeadServiceTest` (1), `WhatsAppLeadServiceTest` (2) — all expect Active and receive Initiated for unassigned automated leads (Owner decision pending).

Additional evidence: cross-module trace (see [04](04-cross-module-consistency.md)), Owner Dashboard Chrome layout at four widths (see [06](06-browser-qa.md)), read-only data checks (see [05](05-data-integrity-and-migrations.md)).

Not run: Docker build, Compose startup, nginx validation, production smoke tests, backup restore, live providers, authenticated browser walkthroughs.

## Minimum release sequence to approve later

1. Owner decisions on WA-01, LS-01 and T-088; fix the confirmed defects.
2. Commit to a release branch (not `main`) and rehearse in staging with a restored production backup.
3. Change the workflow so that it: records the previous digest and assets, takes and verifies a backup, runs migrations in a one-off container **before** recreating web/worker/scheduler, health-checks, then switches assets; and restores the previous digest/assets on failure.
4. Run the read-only production preflight and approve the FIN-01…FIN-04 reconciliation plan.
5. Only then merge to `main` under an approved window.
