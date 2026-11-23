# Production architecture evidence

## Verified locally

- On 23 November 2026, local `HEAD`, `origin/main` and read-only `git ls-remote origin refs/heads/main` all returned `15eda77ab44d4b90466af53e9ca2e02e45b2d1d9`. The checkout started on `main` with 170 modified tracked files, one deleted tracked file, 82 untracked files and zero staged changes. This is a dirty candidate. The commit ID alone cannot identify its contents or establish what is running in production.
- The original 253 dirty paths matched the before-and-after status and SHA-256 comparison for files present on disk. The only new paths were these eight Phase 2D reports.
- FIN-PAY checks the selected vendor's duplicate liabilities while holding the lead and parent locks, before financial writes. The remaining-payable cap rejects excess installments and serializes amount edits with payment recording. FIN-SET rejects ambiguous vendor settlement under the existing cancelled-ride path. BR-01 requires approved payment for ordinary Sales status 10/11 on completed rides and preserves authorized note-only activity and the Super Admin override. [Phase 2C changed-file register](../phase-2c/changed-files.md)
- Local Phase 2C JUnit artifacts show 1,096 SQLite cases, 863 passed, 233 skipped, 25,331 assertions, and 1,096 isolated PostgreSQL cases passed with 29,568 assertions. Both have zero failures and errors. The fresh Phase 2D run passed 16 isolated PostgreSQL cases with 216 assertions in 21.610 seconds. It included the four concurrent request cases, vendor refund assessment, the Sales override and completed-ride installment protection. [Phase 2C regression results](../phase-2c/regression-results.md)
- The candidate Dockerfile installs PHP 8.2 FPM, PostgreSQL client 16 and the ZIP extension. The checked-in container nginx file describes a FastCGI upstream. The tracked host nginx file is empty. The dirty workflow assumes a host-side Compose file, a specific web container, an app-code bind and a storage symlink. These are repository inputs and expectations. [Dockerfile](../../../Dockerfile) · [Workflow](../../../.github/workflows/deploy.yml) · [Container nginx](../../../nginx/default.conf) · [Host nginx file](../../../nginx/host-domain.conf)

## Production facts

No approved production shell, Docker context, or read-only database endpoint was available for this verification. The workstation has an SSH client but supplied no configured SSH host or production connection. The Git remote can confirm repository refs. A repo ref, image tag, or successful CI run alone cannot prove a VPS is serving that image.

| Evidence needed | Status | Required artifact |
|---|---|---|
| Effective Compose, overlays, project and profiles | NOT VERIFIED | Operator-approved redacted service, image, dependency, mount and network projection; reproduce the exact invocation |
| Running release and available rollback image | NOT VERIFIED | Per-service running container image ID, registry digest, platform, and matching build provenance or OCI revision; previous pullable digest and release assets |
| Web and asset topology | NOT VERIFIED | Ingress and TLS termination, running upstream, server document root, public/storage mapping, active asset revision, mounts and reload behavior |
| Workers and scheduler | NOT VERIFIED | Actual launchers, replica counts, queue names, timeout and retry windows, scheduler leader and shared lock/heartbeat location |
| Database | NOT VERIFIED | Effective driver, topology, instance identifier, PostgreSQL version, storage ownership and read-only ledger/catalog evidence |
| Storage | NOT VERIFIED | Runtime and database mounts, external disks, document roots, permissions, free bytes and inodes; include backup scratch filesystem and off-host quota |
| Backup and ZIP capability | NOT VERIFIED | Runtime flags, key presence and recovery custody, encrypted manifest/remote-object metadata, coverage and actual backup-runtime AES capability |

Use a consistent observation timestamp for live evidence. Record container ID, local image config ID and registry manifest digest as distinct identifiers. Resolve a tag to the running artifact through recorded provenance and platform-specific digest mapping. Classify an uncorroborated Git revision or mutable tag as **NOT VERIFIED**. [Read-only collection](readonly-evidence.md)
