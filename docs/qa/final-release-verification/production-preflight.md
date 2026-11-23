# Read-only production preflight

Use the existing [production-preflight.sql](../final-migration-verification/production-preflight.sql) on the host where an authorized operator can access the confirmed PostgreSQL container. Use a dedicated existing read-only database login with `CONNECT`, schema `USAGE` and `SELECT` on the migration ledger. Have the DBA confirm its grants and the actual migration role's privileges separately. The inspection role's privilege results may correctly be false.

## SQL review

The file has 13 result-producing queries. Ten start with `SELECT` and three use `WITH … SELECT` over literal `VALUES` lists. They read the application migration ledger and PostgreSQL catalogs, check built-in session metadata and privileges, and render existing constraint definitions. They request no DML, DDL, row locks, sequence advances, or external calls. The file wraps all queries in `BEGIN READ ONLY` and `ROLLBACK`. Its only `SET LOCAL` statements set the statement limit to 15 seconds and lock wait to two seconds. Ordinary read locks still apply.

All 13 queries returned results in the fresh isolated PostgreSQL run with read-only mode confirmed. The three shell blocks passed Bash syntax checks. Authenticated container access and result values remain to be verified by the production operator.

| Result sets | What to check in the output |
|---|---|
| 1–3 | Confirm database, role, schema, server, replica flag and transaction mode. Verify the cutoff once in batch 71 and zero applied entries for all four candidates. Where using a replica, verify freshness before using the result. |
| 4–5 | Match all required types and check eligible UUID keys. Confirm missing optional financial history tables separately if the schema differs. |
| 6–7 | Confirm the old WhatsApp unique constraint and valid backing index. Verify there is no dependent foreign key. Review replica identity separately if the old backing index is in use. |
| 8–11 | Expect zero rows for new column, relation/index, function and trigger conflicts. A result is possible schema drift or partial application even with an empty candidate ledger. |
| 12–13 | Document available privileges for the inspection role. The migration runner must independently have schema usage/create, PL/pgSQL usage, the appropriate FK/trigger privileges and WhatsApp table-owner rights. |

## Interactive command with password prompt

On the production Docker host, identify the verified container and listener without printing the Docker environment:

```sh
docker ps --format '{{.ID}} {{.Names}} {{.Image}}'
```

Use DBA-confirmed values for `CRM_PG_CONTAINER`, `CRM_PG_PORT`, `CRM_PG_DB`, and `CRM_PG_RO_USER`. This example uses TCP loopback inside the database container. Use the DBA-confirmed in-container endpoint if loopback is unavailable. Do not change the listener or authentication to enable this check.

```sh
docker exec -it \
  -e 'PGOPTIONS=-c default_transaction_read_only=on' \
  "$CRM_PG_CONTAINER" psql -X -W -v ON_ERROR_STOP=1 \
    --host=127.0.0.1 --port="$CRM_PG_PORT" \
    --username="$CRM_PG_RO_USER" --dbname="$CRM_PG_DB"
```

Enter the read-only password at the prompt. In `psql`, confirm the target and identity before pasting the SQL. Replace `public` with the verified effective CRM schema if needed. If the read-only setting, database, role or schema differs from the approved target, exit with `\q`.

```sql
\conninfo
SET search_path TO public, pg_temp;
SELECT current_database(), current_user, current_schema(),
       current_setting('default_transaction_read_only');
```

Paste the complete SQL file, from `BEGIN READ ONLY` through `ROLLBACK`, then use `\q`. The first result should show `transaction_read_only = on`. On an error, stop and exit the session. The DBA verifies deployment-role permissions separately.

## File-driven command with an existing approved password file

Use this option only when a protected libpq password file already exists inside the container for the execution user and read-only account. Keep the SQL file on the host. Supply its absolute path as `CRM_PREFLIGHT_SQL`, the approved in-container credential file path as `CRM_PG_PASSFILE`, and the verified app schema as `CRM_PG_SCHEMA`. No service alias is required.

```bash
set -eu
set -o pipefail
test -r "$CRM_PREFLIGHT_SQL"
{
  printf '%s\n' 'SET search_path TO :"crm_schema", pg_temp;'
  cat -- "$CRM_PREFLIGHT_SQL"
} | docker exec -i \
      -e 'PGOPTIONS=-c default_transaction_read_only=on' \
      -e "PGPASSFILE=$CRM_PG_PASSFILE" \
      "$CRM_PG_CONTAINER" psql -X -w -v ON_ERROR_STOP=1 \
        -v "crm_schema=$CRM_PG_SCHEMA" \
        --host=127.0.0.1 --port="$CRM_PG_PORT" \
        --username="$CRM_PG_RO_USER" --dbname="$CRM_PG_DB"
```

The pipe streams SQL to `psql` without copying it or the password to the container. `-w` aborts if the preconfigured authentication cannot be used. If no approved password file is available, use the interactive option. Keep passwords out of command arguments, shell history, and reported output.

Return the reviewed observation time, identity, read-only state, ledger rows, column comparison, eligible keys, old WhatsApp unique key and dependencies, conflict rows, and migration-role confirmation. Compare with the [production schema matrix](README.md#production-schema-comparison). Production execution remains pending.
