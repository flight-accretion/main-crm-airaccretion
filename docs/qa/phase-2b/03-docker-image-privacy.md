# 03 · Docker image privacy verification

**Status: IMPLEMENTED LOCALLY.** Static check passes. A real `docker build` was **not** run (Docker is not available on this workstation). The CI build after approval must confirm it.

## Findings

- `Dockerfile` runs `COPY . .`, then `composer install --no-dev` (which runs `artisan package:discover`).
- The baseline `.dockerignore` excluded `.git`, `.env*`, `vendor`, `node_modules`, `tests/`, logs, caches and `storage/app/**`, but **not** `docs/` (including the QA reports with financial record IDs) or the **106 tracked root files**. Those include `booking_reminder_log_extract.txt` (26 phone-like and 23 email-like strings), diffs and patches (`*_diff*.txt`, `wave1-local.patch`, `group1-wave1-review.diff`), `qa-failures.xml`, `skipped-tests.log`, ad-hoc PHP scripts (`tmp_set_ride.php`, `tmp_get_now.php`, `tmp_popup_check.php`, `test-imap.php`) and dozens of accidental shell-artefact files.
- **Runtime dependency check:** nothing at runtime reads those files. `composer.json` autoloads only `app/`, `database/factories`, `database/seeders` and `app/Helpers/helper.php`. `base_path()` references are to `.env`, `routes/*` and a non-existent `seeders/data/*`. The root files needed are `artisan`, `composer.json`, `composer.lock` and `server.php`. `tools/blade_directive_checker.php` is a developer tool.

## Change

| File | Baseline | Risk | Minimal change | Compatibility |
|---|---|---|---|---|
| `.dockerignore` | Deny-list | Any new root file, report or extract is shipped automatically | **Allowlist:** exclude `*`, re-include `app`, `bootstrap`, `config`, `database`, `public`, `resources`, `routes`, `storage`, `artisan`, `composer.json`, `composer.lock`, `server.php`; keep every previous exclusion; add `**/*.sql`, `**/*.sql.gz`, `**/*.dump`, `**/*.bak` | The image contains the same runtime tree as before. `docs/`, `tests/`, `tools/` and root clutter are gone. The Dockerfile is unchanged. |

The tracked file itself was **not** deleted, and Git history was **not** rewritten.

## Regression test

`tests/Unit/DockerBuildContextTest.php` evaluates the `.dockerignore` rules (ordered, last match wins, parent-directory matches, `**/`) against every Git-tracked file.

- **Before the change: 3 of 3 failed** (`booking_reminder_log_extract.txt` included; every root artefact included).
- **After the change: 3 of 3 pass, 20,193 assertions:**
  - named sensitive files are excluded;
  - named runtime files are kept;
  - every tracked file under the runtime directories is kept, and every other tracked file outside `storage/` is excluded.

## Exposure already published (authorized remediation required)

- `booking_reminder_log_extract.txt` was added in commit `0e322f39` on **2026-07-27**. It is present in 210 commits up to the baseline `15eda77a` and in GitHub history.
- Every image built by the workflow since that date (tags `latest` and `<sha>` on Docker Hub) contains it.
- Docker Hub visibility (public or private) and the list of pushed tags must be checked by the owner.

**Proposed remediation (needs approval):**

1. Owner checks Docker Hub repository visibility; if public, make it private immediately.
2. After the allowlist is deployed, delete old image tags from Docker Hub under an approved retention decision, keeping the currently deployed digest for rollback.
3. Remove the file from the working tree in a reviewed commit (`git rm --cached` plus `.gitignore`).
4. History rewrite (`git filter-repo`) is optional and disruptive (it changes every SHA and needs a force-push). Decide with the owner; the data stays in old clones regardless.
5. Assess whether the extract contains customer personal data that requires internal privacy handling.
