<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrective migration for the automation monitoring tables created on
 * 2026-12-09. Those migrations are already applied in local environments,
 * so their definitions are left untouched and every correction lives here.
 *
 * - scheduled_task_runs: human readable summary, scheduler process id,
 *   correlation basis, and a partial unique index that makes "missed"
 *   occurrence rows idempotent.
 * - queue_job_executions: durable per-attempt dedupe key, worker link,
 *   business outcome, manual retry cycle and supersession (so historical
 *   retrying attempts are not counted as live retries forever).
 * - automation_incidents: readable component name and recovery evidence.
 * - queue_health_snapshots: physical storage key, expired reservations and
 *   explicit availability (unavailable metrics are never stored as zero).
 * - automation_worker_heartbeats: worker options and stale detection time.
 * - New: automation_scheduled_tasks (schedule registry used for missed cron
 *   detection and the dashboard), automation_circuit_breakers (persistent
 *   provider protection), automation_daily_aggregates (history that survives
 *   detailed retention cleanup) and automation_monitoring_state (key/value).
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('scheduled_task_runs', function (Blueprint $table) {
            $table->string('task_summary', 255)->nullable()->after('command');
            $table->unsignedBigInteger('process_id')->nullable()->after('hostname');
            $table->string('correlation', 30)->nullable()->after('process_id');
        });

        Schema::table('queue_job_executions', function (Blueprint $table) {
            $table->string('dedupe_key', 191)->nullable()->unique()->after('execution_uuid');
            $table->string('job_id', 100)->nullable()->after('job_uuid');
            $table->string('component_key', 191)->nullable()->after('job_class');
            $table->string('worker_key', 64)->nullable()->after('hostname');
            $table->string('business_status', 30)->nullable()->after('status');
            $table->string('business_error_type', 100)->nullable()->after('business_status');
            $table->unsignedInteger('retry_cycle')->default(1)->after('max_attempts');
            $table->boolean('is_manual_retry')->default(false)->after('retry_cycle');
            $table->unsignedInteger('timeout_seconds')->nullable()->after('is_manual_retry');
            $table->timestamp('superseded_at')->nullable()->after('next_retry_at');

            $table->index(['job_uuid', 'created_at'], 'qje_job_uuid_created_idx');
            $table->index(['component_key', 'created_at'], 'qje_component_created_idx');
            $table->index(['status', 'superseded_at'], 'qje_status_superseded_idx');
        });

        Schema::table('automation_incidents', function (Blueprint $table) {
            $table->string('component_name', 255)->nullable()->after('component_key');
            $table->string('recovery_type', 50)->nullable()->after('recovered_at');
            $table->string('resolved_by', 64)->nullable()->after('resolved_at');
            $table->index(['component_type', 'component_key', 'status'], 'ai_component_status_idx');
        });

        Schema::table('queue_health_snapshots', function (Blueprint $table) {
            $table->string('storage_key', 191)->nullable()->after('queue');
            $table->boolean('available')->default(true)->after('storage_key');
            $table->unsignedBigInteger('expired_reservation_count')->nullable()->after('processing_count');
            $table->index(['queue', 'captured_at'], 'qhs_queue_captured_idx');
        });

        // Unavailable measurements must be NULL, never a misleading zero.
        Schema::table('queue_health_snapshots', function (Blueprint $table) {
            $table->unsignedBigInteger('pending_count')->nullable()->default(null)->change();
            $table->unsignedBigInteger('processing_count')->nullable()->default(null)->change();
            $table->unsignedBigInteger('delayed_count')->nullable()->default(null)->change();
            $table->unsignedBigInteger('failed_count')->nullable()->default(null)->change();
        });

        Schema::table('automation_worker_heartbeats', function (Blueprint $table) {
            $table->unsignedInteger('timeout_seconds')->nullable()->after('process_id');
            $table->unsignedInteger('max_tries')->nullable()->after('timeout_seconds');
            $table->timestamp('stale_detected_at')->nullable()->after('stopped_at');
            $table->index(['status', 'last_seen_at'], 'awh_status_seen_idx');
        });

        Schema::create('automation_scheduled_tasks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('task_key', 64)->unique();
            $table->string('command', 191);
            $table->string('summary', 255);
            $table->string('expression', 100);
            $table->string('timezone', 64);
            $table->boolean('run_in_background')->default(false);
            $table->boolean('without_overlapping')->default(false);
            $table->unsignedInteger('mutex_expires_minutes')->nullable();
            $table->boolean('has_filters')->default(false);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('next_due_at')->nullable();
            $table->timestamp('checked_until')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index('last_seen_at');
        });

        Schema::create('automation_circuit_breakers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('scope_key', 64)->unique();
            $table->string('provider', 50);
            $table->string('operation', 100);
            $table->string('scope_label', 255);
            $table->string('state', 20)->default('closed');
            $table->string('failure_category', 100)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('open_until')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('probe_token', 64)->nullable();
            $table->timestamp('probe_started_at')->nullable();
            $table->string('config_fingerprint', 64)->nullable();
            $table->text('last_error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['state', 'open_until']);
        });

        Schema::create('automation_daily_aggregates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->date('metric_date');
            $table->string('component_type', 50);
            $table->string('component_key', 191);
            $table->string('component_name', 255)->nullable();
            $table->unsignedBigInteger('attempts')->default(0);
            $table->unsignedBigInteger('unique_completed')->default(0);
            $table->unsignedBigInteger('retry_attempts')->default(0);
            $table->unsignedBigInteger('terminal_failures')->default(0);
            $table->unsignedBigInteger('business_failures')->default(0);
            $table->unsignedBigInteger('succeeded')->default(0);
            $table->unsignedBigInteger('failed')->default(0);
            $table->unsignedBigInteger('missed')->default(0);
            $table->unsignedBigInteger('skipped')->default(0);
            $table->timestamp('aggregated_at');
            $table->timestamps();
            $table->unique(['metric_date', 'component_type', 'component_key'], 'ada_date_component_unique');
        });

        Schema::create('automation_monitoring_state', function (Blueprint $table) {
            $table->string('state_key', 100)->primary();
            $table->json('state_value')->nullable();
            $table->timestamps();
        });

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement(
                "CREATE UNIQUE INDEX str_missed_occurrence_unique ON scheduled_task_runs (task_key, scheduled_at) WHERE status = 'missed'"
            );
        }
    }

    public function down()
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS str_missed_occurrence_unique');
        }

        Schema::dropIfExists('automation_monitoring_state');
        Schema::dropIfExists('automation_daily_aggregates');
        Schema::dropIfExists('automation_circuit_breakers');
        Schema::dropIfExists('automation_scheduled_tasks');

        Schema::table('automation_worker_heartbeats', function (Blueprint $table) {
            $table->dropIndex('awh_status_seen_idx');
            $table->dropColumn(['timeout_seconds', 'max_tries', 'stale_detected_at']);
        });

        Schema::table('queue_health_snapshots', function (Blueprint $table) {
            $table->dropIndex('qhs_queue_captured_idx');
            $table->dropColumn(['storage_key', 'available', 'expired_reservation_count']);
        });

        Schema::table('automation_incidents', function (Blueprint $table) {
            $table->dropIndex('ai_component_status_idx');
            $table->dropColumn(['component_name', 'recovery_type', 'resolved_by']);
        });

        Schema::table('queue_job_executions', function (Blueprint $table) {
            $table->dropIndex('qje_job_uuid_created_idx');
            $table->dropIndex('qje_component_created_idx');
            $table->dropIndex('qje_status_superseded_idx');
            $table->dropUnique(['dedupe_key']);
            $table->dropColumn([
                'dedupe_key', 'job_id', 'component_key', 'worker_key', 'business_status',
                'business_error_type', 'retry_cycle', 'is_manual_retry', 'timeout_seconds', 'superseded_at',
            ]);
        });

        Schema::table('scheduled_task_runs', function (Blueprint $table) {
            $table->dropColumn(['task_summary', 'process_id', 'correlation']);
        });
    }
};
