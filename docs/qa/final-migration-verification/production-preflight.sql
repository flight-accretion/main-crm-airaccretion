-- Run in psql against the intended CRM database, with its normal application
-- schema first on search_path. Catalog privilege results describe current_user.
BEGIN READ ONLY;
SET LOCAL statement_timeout = '15s';
SET LOCAL lock_timeout = '2s';

-- 1. Identity and migration ledger. Expect the reported cutoff once, in batch 71.
SELECT current_database() AS database_name, current_schema() AS application_schema,
       current_user AS inspection_role, current_setting('search_path') AS search_path,
       current_setting('server_version') AS server_version,
       current_setting('transaction_read_only') AS transaction_read_only,
       pg_is_in_recovery() AS is_replica;
SELECT migration, batch FROM migrations
WHERE batch >= 71 OR migration >= '2026_11_16_120000_add_msg91_template_reconciliation'
ORDER BY batch, id;
WITH candidates(migration) AS (VALUES
  ('2026_11_19_125102_add_channel_to_whatsapp_conversations'),
  ('2026_11_21_120000_create_customer_payment_reversals'),
  ('2026_11_21_143358_create_invoice_versions_table'),
  ('2026_11_23_020000_create_operations_whatsapp_reply_attempts')
)
SELECT c.migration, count(m.id) AS applied_rows, array_agg(m.batch) FILTER (WHERE m.id IS NOT NULL) AS batches
FROM candidates c LEFT JOIN migrations m USING (migration)
GROUP BY c.migration ORDER BY c.migration;

-- 2. Existing application and trigger columns. NULL actual_type means missing.
WITH expected(table_name, column_name, expected_type) AS (VALUES
  ('whatsapp_conversations','id','uuid'),
  ('whatsapp_conversations','contact_id','uuid'),
  ('whatsapp_contacts','id','uuid'),
  ('whatsapp_messages','conversation_id','uuid'),
  ('payment_audit_trail','id','uuid'),
  ('payment_audit_trail','lead_followup_id','uuid'),
  ('payment_audit_trail','payment_status','integer'),
  ('payment_audit_trail','paid_amount','numeric(15,2)'),
  ('lead_followups','id','uuid'),
  ('lead_followups','lead_id','uuid'),
  ('leads','id','uuid'),
  ('users','id','uuid'),
  ('invoices','id','uuid'),
  ('vouchers','lead_id','uuid'),
  ('lead_vendor_payments','lead_id','uuid'),
  ('vendor_refunds','lead_id','uuid'),
  ('lead_refunds','lead_followup_id','uuid'),
  ('followup_deletion_audits','lead_id','uuid')
)
SELECT e.*, pg_catalog.format_type(a.atttypid, a.atttypmod) AS actual_type,
       a.attnotnull AS not_null
FROM expected e
LEFT JOIN pg_attribute a
  ON a.attrelid = to_regclass(format('%I.%I', current_schema(), e.table_name))
 AND a.attname = e.column_name AND a.attnum > 0 AND NOT a.attisdropped
ORDER BY e.table_name, e.column_name;

-- 3. FK targets need a valid nonpartial, immediate unique key on UUID id.
WITH targets(table_name) AS (VALUES
  ('leads'), ('users'), ('invoices'), ('payment_audit_trail')
)
SELECT t.table_name, c.oid IS NOT NULL AS table_exists,
       EXISTS (
         SELECT 1 FROM pg_index i JOIN pg_attribute a
           ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
         WHERE i.indrelid = c.oid AND a.attname = 'id'
           AND a.atttypid = 'uuid'::regtype AND i.indnkeyatts = 1
           AND i.indisunique AND i.indisvalid AND i.indisready AND i.indimmediate
           AND i.indpred IS NULL AND i.indexprs IS NULL
       ) AS uuid_id_has_eligible_unique_key,
       CASE WHEN c.oid IS NOT NULL AND EXISTS (
         SELECT 1 FROM pg_attribute a WHERE a.attrelid = c.oid
           AND a.attname = 'id' AND a.attnum > 0 AND NOT a.attisdropped
       ) THEN has_column_privilege(c.oid, 'id', 'REFERENCES') END AS inspection_role_has_references
FROM targets t LEFT JOIN pg_class c
  ON c.oid = to_regclass(format('%I.%I', current_schema(), t.table_name))
ORDER BY t.table_name;

-- 4. WhatsApp old key, backing index, and relationships. Expect UNIQUE (contact_id).
SELECT c.conname, c.contype, c.convalidated, c.condeferrable,
       pg_get_constraintdef(c.oid) AS definition,
       i.indisvalid AS backing_index_valid,
       i.indisreplident AS backing_index_is_replica_identity
FROM pg_constraint c LEFT JOIN pg_index i ON i.indexrelid = c.conindid
WHERE c.conrelid = to_regclass(format('%I.whatsapp_conversations', current_schema()))
   OR (c.contype = 'f' AND c.confrelid = to_regclass(format('%I.whatsapp_conversations', current_schema())))
ORDER BY c.conrelid, c.conname;

-- Zero rows expected. An FK backed by the old key would prevent its removal.
SELECT f.conrelid::regclass AS referencing_table, f.conname,
       pg_get_constraintdef(f.oid) AS definition
FROM pg_constraint old_key JOIN pg_constraint f ON f.conindid = old_key.conindid
WHERE old_key.conrelid = to_regclass(format('%I.whatsapp_conversations', current_schema()))
  AND old_key.conname = 'whatsapp_conversations_contact_id_unique'
  AND old_key.contype = 'u' AND f.contype = 'f';

-- 5. Partial application or conflicting names. Expect zero rows in all four results.
SELECT attname FROM pg_attribute
WHERE attrelid = to_regclass(format('%I.whatsapp_conversations', current_schema()))
  AND attname = 'channel' AND attnum > 0 AND NOT attisdropped;

SELECT c.relname, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = current_schema() AND c.relname IN (
  'wa_conversations_contact_channel_unique', 'wa_conversations_channel_index',
  'customer_payment_reversals', 'customer_payment_reversals_pkey',
  'customer_payment_reversals_payment_audit_id_unique', 'customer_payment_reversals_lead_id_index',
  'customer_payment_reversals_reference_unique', 'customer_payment_reversals_created_at_index',
  'invoice_versions', 'invoice_versions_pkey', 'invoice_versions_invoice_id_version_number_unique',
  'operations_whatsapp_reply_attempts', 'operations_whatsapp_reply_attempts_pkey'
) ORDER BY c.relname;

SELECT p.proname, pg_get_function_identity_arguments(p.oid) AS arguments
FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = current_schema() AND (p.proname,
  oidvectortypes(p.proargtypes)) IN (
    ('crm_financial_history','uuid'), ('crm_protect_financial_delete',''),
    ('crm_preserve_payment_audit',''), ('crm_validate_reversal',''),
    ('crm_lock_payment_parent','')
  ) ORDER BY p.proname;

SELECT c.relname, t.tgname FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = current_schema() AND NOT t.tgisinternal AND t.tgname IN (
  'crm_protect_lead','crm_protect_followup','crm_preserve_payment',
  'crm_validate_reversal','crm_lock_parent'
) ORDER BY c.relname, t.tgname;

-- 6. DDL capability. A DBA should confirm these checks for the actual migration role.
SELECT has_schema_privilege(current_schema(), 'USAGE') AS schema_usage,
       has_schema_privilege(current_schema(), 'CREATE') AS schema_create,
       EXISTS (SELECT 1 FROM pg_language WHERE lanname = 'plpgsql'
               AND has_language_privilege(oid, 'USAGE')) AS plpgsql_usage;
SELECT c.relname, pg_get_userbyid(c.relowner) AS table_owner,
       pg_has_role(c.relowner, 'USAGE') AS inspection_role_has_owner_privileges,
       has_table_privilege(c.oid, 'TRIGGER') AS inspection_role_can_create_trigger
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = current_schema() AND c.relname IN (
  'whatsapp_conversations','leads','lead_followups','payment_audit_trail',
  'lead_refunds','vouchers','lead_vendor_payments','vendor_refunds'
) ORDER BY c.relname;

ROLLBACK;
