<?php

namespace App\Services\Automation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Single choke point for monitoring writes.
 *
 * - Monitoring can be disabled by config.
 * - Missing tables (deployment before migrations) silently disable writes
 *   for that table; availability is re-checked every 60 seconds so long
 *   running workers pick up tables created later.
 * - Inside an existing transaction the write runs in a savepoint, so a
 *   failed monitoring statement on PostgreSQL never aborts the caller's
 *   business transaction.
 * - Failures are logged at most once per minute per reason.
 */
class MonitoringGuard
{
    private array $tableCache = [];

    private array $lastLogged = [];

    public function enabled(): bool
    {
        return (bool) config('automation_monitoring.enabled', true);
    }

    public function tableAvailable(string $table): bool
    {
        $now = time();
        $cached = $this->tableCache[$table] ?? null;

        if ($cached && $now - $cached['checked'] < 60) {
            return $cached['available'];
        }

        try {
            $available = Schema::hasTable($table);
        } catch (Throwable $e) {
            $available = false;
        }

        $this->tableCache[$table] = ['available' => $available, 'checked' => $now];

        return $available;
    }

    public function forgetTableCache(): void
    {
        $this->tableCache = [];
    }

    /**
     * Run a monitoring write. Returns the callback result, or $fallback when
     * monitoring is disabled, the tables are missing or the write failed.
     */
    public function run(array $tables, callable $callback, $fallback = null, string $context = 'monitoring')
    {
        if (!$this->enabled()) {
            return $fallback;
        }

        foreach ($tables as $table) {
            if (!$this->tableAvailable($table)) {
                return $fallback;
            }
        }

        try {
            if (DB::transactionLevel() > 0) {
                return DB::transaction(fn () => $callback());
            }

            return $callback();
        } catch (Throwable $e) {
            $this->report($context, $e);

            return $fallback;
        }
    }

    public function report(string $context, Throwable $e): void
    {
        try {
            $key = $context . '|' . get_class($e);
            $now = time();

            if (($this->lastLogged[$key] ?? 0) > $now - 60) {
                return;
            }

            $this->lastLogged[$key] = $now;

            Log::warning('crm.automation_monitoring.write_failed', [
                'context' => $context,
                'exception_type' => get_class($e),
            ]);
        } catch (Throwable $ignored) {
            // Monitoring must never interrupt CRM execution.
        }
    }
}
