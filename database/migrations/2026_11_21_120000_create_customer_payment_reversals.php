<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up()
    {
        Schema::create('customer_payment_reversals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('payment_audit_id')->unique();
            $table->uuid('lead_id')->index();
            $table->decimal('amount', 15, 2);
            $table->text('reason');
            $table->uuid('actor_id');
            $table->uuid('reference')->unique();
            $table->json('context')->nullable();
            $table->timestampTz('created_at')->index();
            $table->foreign('payment_audit_id')->references('id')->on('payment_audit_trail')->onDelete('restrict');
            $table->foreign('lead_id')->references('id')->on('leads')->onDelete('restrict');
            $table->foreign('actor_id')->references('id')->on('users')->onDelete('restrict');
        });
        if (DB::getDriverName() !== 'pgsql') return;
        DB::statement('ALTER TABLE customer_payment_reversals ADD CONSTRAINT cpr_positive_amount CHECK (amount > 0)');
        DB::unprepared(<<<'SQL'
CREATE FUNCTION crm_financial_history(p_lead uuid) RETURNS boolean LANGUAGE plpgsql AS $$
DECLARE t text; found boolean;
BEGIN
  FOREACH t IN ARRAY ARRAY['vouchers','lead_vendor_payments','vendor_refunds','customer_payment_reversals','followup_deletion_audits'] LOOP
    IF to_regclass(t) IS NOT NULL THEN
      EXECUTE format('SELECT EXISTS(SELECT 1 FROM %I WHERE lead_id=$1)',t) INTO found USING p_lead;
      IF found THEN RETURN true; END IF;
    END IF;
  END LOOP;
  FOREACH t IN ARRAY ARRAY['payment_audit_trail','lead_refunds'] LOOP
    IF to_regclass(t) IS NOT NULL THEN
      EXECUTE format('SELECT EXISTS(SELECT 1 FROM %I x JOIN lead_followups f ON f.id=x.lead_followup_id WHERE f.lead_id=$1)',t) INTO found USING p_lead;
      IF found THEN RETURN true; END IF;
    END IF;
  END LOOP;
  RETURN false;
END $$;
CREATE FUNCTION crm_protect_financial_delete() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE parent uuid;
BEGIN
  IF TG_TABLE_NAME='leads' THEN parent:=OLD.id; ELSE parent:=OLD.lead_id; END IF;
  PERFORM id FROM leads WHERE id=parent FOR UPDATE;
  IF crm_financial_history(parent) THEN
    RAISE EXCEPTION 'Financial history must be retained' USING ERRCODE='23503';
  END IF;
  RETURN OLD;
END $$;
CREATE TRIGGER crm_protect_lead BEFORE DELETE ON leads FOR EACH ROW EXECUTE FUNCTION crm_protect_financial_delete();
CREATE TRIGGER crm_protect_followup BEFORE DELETE ON lead_followups FOR EACH ROW EXECUTE FUNCTION crm_protect_financial_delete();
CREATE FUNCTION crm_preserve_payment_audit() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP='DELETE' OR EXISTS(SELECT 1 FROM customer_payment_reversals WHERE payment_audit_id=OLD.id) THEN
    RAISE EXCEPTION 'Payment audit evidence must be retained' USING ERRCODE='23503';
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER crm_preserve_payment BEFORE DELETE OR UPDATE ON payment_audit_trail FOR EACH ROW EXECUTE FUNCTION crm_preserve_payment_audit();
CREATE FUNCTION crm_validate_reversal() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p payment_audit_trail%ROWTYPE; parent uuid;
BEGIN
  IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Reversal ledger is immutable' USING ERRCODE='23503'; END IF;
  SELECT f.lead_id INTO parent FROM payment_audit_trail a JOIN lead_followups f ON f.id=a.lead_followup_id WHERE a.id=NEW.payment_audit_id;
  PERFORM id FROM leads WHERE id=parent FOR UPDATE;
  SELECT * INTO p FROM payment_audit_trail WHERE id=NEW.payment_audit_id FOR UPDATE;
  IF p.id IS NULL
     OR p.payment_status IS DISTINCT FROM 1
     OR p.paid_amount IS NULL
     OR p.paid_amount <= 0
     OR p.paid_amount IS DISTINCT FROM NEW.amount
     OR parent IS DISTINCT FROM NEW.lead_id THEN
    RAISE EXCEPTION 'Invalid approved installment reversal' USING ERRCODE='23514';
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER crm_validate_reversal BEFORE INSERT OR UPDATE OR DELETE ON customer_payment_reversals FOR EACH ROW EXECUTE FUNCTION crm_validate_reversal();
CREATE FUNCTION crm_lock_payment_parent() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE parent uuid;
BEGIN
  IF TG_TABLE_NAME IN ('payment_audit_trail','lead_refunds') THEN
    SELECT lead_id INTO parent FROM lead_followups WHERE id=NEW.lead_followup_id;
  ELSE parent:=NEW.lead_id; END IF;
  IF parent IS NOT NULL THEN
    PERFORM id FROM leads WHERE id=parent FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Financial parent missing' USING ERRCODE='23503'; END IF;
  END IF;
  RETURN NEW;
END $$;
SQL);
        foreach (['payment_audit_trail','lead_refunds','vouchers','lead_vendor_payments','vendor_refunds','lead_followups'] as $table) {
            if (Schema::hasTable($table)) DB::statement("CREATE TRIGGER crm_lock_parent BEFORE INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION crm_lock_payment_parent()");
        }
    }

    public function down()
    {
        if (DB::table('customer_payment_reversals')->exists()) throw new RuntimeException('Reversal history exists. Use forward recovery; never discard financial adjustments.');
        if (DB::getDriverName() === 'pgsql') {
            foreach (['payment_audit_trail','lead_refunds','vouchers','lead_vendor_payments','vendor_refunds','lead_followups'] as $table) {
                if (Schema::hasTable($table)) DB::statement("DROP TRIGGER IF EXISTS crm_lock_parent ON {$table}");
            }
            DB::unprepared('DROP TRIGGER crm_protect_lead ON leads; DROP TRIGGER crm_protect_followup ON lead_followups; DROP TRIGGER crm_preserve_payment ON payment_audit_trail; DROP TRIGGER crm_validate_reversal ON customer_payment_reversals; DROP FUNCTION crm_lock_payment_parent(); DROP FUNCTION crm_validate_reversal(); DROP FUNCTION crm_preserve_payment_audit(); DROP FUNCTION crm_protect_financial_delete(); DROP FUNCTION crm_financial_history(uuid);');
        }
        Schema::dropIfExists('customer_payment_reversals');
    }
};
