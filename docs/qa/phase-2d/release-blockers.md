# Remaining release blockers

**BLOCKED — DEPLOYMENT NOT APPROVED.**

| Gate | Current state | Required owner and evidence |
|---|---|---|
| Approved production observation | NOT VERIFIED | Operations supplies approved read-only access or collects the redacted runtime, Compose, proxy, volume and service evidence in the operator procedure. |
| Release identity and rollback material | NOT VERIFIED | Operations and Release Engineering map each running digest to a source revision, prove the previous digest is retrievable and preserve its matching asset/config revision. |
| Live migration ledger and schema | NOT VERIFIED | DBA supplies full read-only ledger/catalog export and comparison against the approved candidate, including older altered migration source files. Rehearse ordered migration, interruption handling and compatible recovery. |
| Backup settings, coverage, capacity and AES | NOT VERIFIED | Operations and Backup Owner establish effective flags, key custody, real encrypt/decrypt capability, full business-document coverage, destination metadata and measured free-space/quota thresholds. |
| Staging recovery and release drills | NOT RUN | Operations and DBA restore a matching backup set into a new isolated target, validate integrity, rehearse cutover and both recovery paths, record measured RPO/RTO and obtain Owner acceptance. |
| Safe workflow and publish approval | PROPOSED | Release Engineering binds the proposal to confirmed topology, validates image privacy and digest provenance, and gets protected-workflow approval. Active workflow settings and registry exposure require separate evidence. |
| Role and provider acceptance | OPEN | Owner completes role-based staging QA. Operations confirms provider contracts, prior exposure and credential handling through the earlier release gates. |
| Historical data | OPEN | Owner and Accounts reconcile separately identified financial exceptions and approve any proposed remediation. Use the Phase 2C hold/exception register. |

The repo ref and local tests satisfy only the local evidence gate. Keep deployment blocked until verified production evidence, an accepted staging rehearsal and an approved recovery plan satisfy the release gates. [Operator commands](readonly-evidence.md) · [Earlier exception register](../phase-2c/release-blockers.md)
