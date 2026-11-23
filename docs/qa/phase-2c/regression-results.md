# Phase 2C regression results

PHP 8.2.12 and PHPUnit 9.6.34. Full runs use Laravel's standard PHPUnit bootstrap and a temporary, credential-free `.env.testing`. Ordinary tests use in-memory SQLite in both runs. In the second run, PostgreSQL-only cases use the existing marked QA directory, local database `accretion_wave1_qa`, and restricted role `accretion_wave1_qa_role`. The QA bootstrap suppresses outbound HTTP and uses a log mailer. The two suites are sequential because the backup tests share application resources.

| Full suite | Tests | Passed | Failed | Errors | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|---:|---:|---:|
| SQLite | 1,096 | 863 | 0 | 0 | 233 | 25,331 | 1:19.427 |
| Isolated QA PostgreSQL | 1,096 | 1,096 | 0 | 0 | 0 | 29,568 | 4:02.897 |

The first SQLite attempt used an adapted legacy bootstrap, which left QA PostgreSQL enabled inside the restricted sandbox. It ended with 1,096 cases, 833 passed, 4 failed, 259 errors, 0 skips and 25,129 assertions in 3:40.668. The runner recorded 233 loopback permission errors, 19 unreadable fake storage roots and seven unreadable libphonenumber metadata errors. Two invoice GST tests and two call-summary log replay tests also failed under that runner. The native-bootstrap rerun passed all four without changes to those workflows.

The [implementation report](README.md#local-regression) records the targeted failing-first and post-fix counts. PHP syntax checks passed for all nine Phase 2C PHP files. Scoped `git diff --check` passed for tracked PHP files touched this phase.

The SQLite run included nine backup protection cases with 49 assertions, three Docker build-context cases with 20,193 assertions, and six credential-redactor cases with 99 assertions. Docker image construction and staging restore remain external release checks.

The PostgreSQL run included all 13 Phase 1 business-rule cases (95 assertions), all 13 Phase 2C vendor finance cases (104 assertions), and all five WhatsApp credential-redaction integration cases (81 assertions). Both final runners exited 0 with zero warnings. The temporary testing environment file was removed.
