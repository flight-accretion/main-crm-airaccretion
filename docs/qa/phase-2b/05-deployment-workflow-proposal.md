# 05 · Deployment workflow proposal

**The active `.github/workflows/deploy.yml` was NOT changed.** Its triggers, steps and secrets are untouched because the production Compose topology is still unverified ([phase-2a/08](../phase-2a/08-production-information-required.md)). The candidate is in [deploy.proposed.yml.txt](deploy.proposed.yml.txt): a non-executing `.txt` file outside `.github/workflows`, with `<PLACEHOLDERS>` for every unverified service name.

## Current workflow issues and how the proposal addresses them

| # | Requirement | Current | Proposed |
|---|---|---|---|
| 1 | Immutable image digest | Mutable `latest` retagged before verification | Build pushes `:<sha>` only; deploy uses `repo@sha256:…`; `latest` is moved **only after** success |
| 2 | Previous release reference | None | Running image ID and previous `public` path recorded in `releases/<ts>-<sha>/` |
| 3 | Asset snapshot and preservation | `rm -rf app-code/public` before the release | New assets staged in `releases/…/public`; active assets untouched until an atomic symlink switch |
| 4 | Backup verification | None | `release-backup.sh` (DB + storage, SHA-256), `sha256sum -c` gate; script to be written once DB topology is known (template in [phase-2a/04](../phase-2a/04-backup-restore-rehearsal-plan.md)) |
| 5 | Migration compatibility gate | None | `migrate:status` and `migrate --pretend` from the new image; compared with the owner-approved expected list; abort on surprises |
| 6 | Controlled migration sequencing | Migrate after all containers restart | Maintenance mode, then scheduler stop, worker drain and stop, backup, then migrate in a **one-off container**, all before new code serves traffic |
| 7 | Worker and scheduler coordination | All force-recreated together | Scheduler stopped first; `queue:restart` and drain; workers and exactly one scheduler started last, on the same digest |
| 8 | Health checks | None | `release-health.sh`: login page, an authenticated read-only dashboard, the invoice list, a static asset, `crm:production-safety-check`, `queue:health`, `crm:scheduler-health` |
| 9 | Failure detection | `set -eu` only | `set -euo pipefail`; every gate exits non-zero; the release directory keeps the evidence |
| 10 | Application rollback | Impossible (old assets deleted, old image untracked) | Restart the app, workers and scheduler on `previous_image_id` and switch the symlink back to `previous_public`, **if** old code is proven compatible with the migrated schema (staging) |
| 11 | Database restore limitations | Not addressed | See below |
| — | Trigger | Any push to `main` | `workflow_dispatch` plus a protected `production` environment with the Owner as required reviewer; a test job gates the build |

## Application rollback is not database rollback

- **App rollback** returns code and assets only. The schema stays migrated. This is safe only for migrations proven backward-compatible. For the 4 pending migrations: three are additive (old code ignores them). The WhatsApp `channel` uniqueness change needs a staging proof that the old Sales inbox still works.
- **`migrate:rollback` is not a recovery path:** the reversal, invoice-version and reply-attempt migrations refuse `down()` once history exists, and forcing them would delete financial history.
- **A database restore** returns to the step-5 backup. While writes are frozen (steps 4–8), the data-loss window is zero. After step 9 (traffic open), a restore **discards real payments, reversals, invoices and messages** written since. It requires an owner decision, the recorded write-cutoff time, and a plan to re-enter lost transactions. Prefer fixing forward.

## Before adoption

1. Fill every placeholder from the verified Compose file.
2. Write `scripts/release-backup.sh` and `scripts/release-health.sh` against the real topology.
3. Rehearse the full sequence and both rollback branches on staging with a restored backup, recording timings.
4. Owner approval to replace the active workflow and change its trigger.
