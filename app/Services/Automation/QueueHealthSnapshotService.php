<?php

namespace App\Services\Automation;

use App\Models\QueueHealthSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Point-in-time queue snapshots for database-driver queues.
 *
 * Counts mirror Illuminate\Queue\DatabaseQueue::pop() semantics:
 *  pending    = available now (reserved_at NULL and available_at <= now)
 *               + expired reservations (reserved_at <= now - retry_after),
 *               which Laravel hands to the next worker;
 *  processing = unexpired reservation (a worker claimed it; this alone does
 *               not prove the worker is still alive);
 *  delayed    = reserved_at NULL and available_at > now;
 *  retrying   = jobs with attempts >= 1 not held by a live reservation (automatic retry,
 *               self-release, or an expired reservation of a crashed worker), waiting
 *               for their next attempt (available now or in backoff).
 * All counts come from ONE statement, so a job moving between states while
 * the snapshot runs is counted exactly once (PostgreSQL statement snapshot).
 */
class QueueHealthSnapshotService
{
    /**
     * Unique physical queues among the configured monitored queues.
     *
     * @return array<string, array{connection:string, queue:string, storage:string}>
     */
    public function monitoredQueues(): array
    {
        $result = [];

        foreach ((array) config('automation_monitoring.queues', []) as $connection => $queues) {
            foreach ((array) $queues as $queue) {
                $storage = $this->storageKey((string) $connection);
                $identity = ($storage ?? 'unknown:' . $connection) . '|' . $queue;

                if (!isset($result[$identity])) {
                    $result[$identity] = ['connection' => (string) $connection, 'queue' => (string) $queue, 'storage' => $storage];
                }
            }
        }

        return $result;
    }

    public function storageKey(string $connection): ?string
    {
        $config = config('queue.connections.' . $connection);

        if (!is_array($config) || ($config['driver'] ?? null) !== 'database') {
            return null;
        }

        return 'database:' . ($config['connection'] ?? config('database.default')) . ':' . ($config['table'] ?? 'jobs');
    }

    /** Connections that read the same physical storage. */
    public function connectionsSharing(string $storageKey): array
    {
        return collect(array_keys((array) config('queue.connections', [])))
            ->filter(fn ($name) => $this->storageKey($name) === $storageKey)
            ->values()
            ->all();
    }

    public function capture(string $connection, string $queue): QueueHealthSnapshot
    {
        $config = config('queue.connections.' . $connection);
        $storage = $this->storageKey($connection);

        if (!is_array($config) || $storage === null) {
            throw new RuntimeException('Unsupported queue monitoring driver');
        }

        $capturedAt = now()->startOfMinute();
        $database = DB::connection($config['connection'] ?? null);
        $table = $config['table'] ?? 'jobs';
        $timestamp = now()->timestamp;
        $retryAfter = (int) ($config['retry_after'] ?? 90);
        $expired = $timestamp - $retryAfter;

        $row = $database->table($table)
            ->where('queue', $queue)
            ->selectRaw('SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) AS available_now', [$timestamp])
            ->selectRaw('SUM(CASE WHEN reserved_at IS NOT NULL AND reserved_at <= ? THEN 1 ELSE 0 END) AS expired_reserved', [$expired])
            ->selectRaw('SUM(CASE WHEN reserved_at IS NOT NULL AND reserved_at > ? THEN 1 ELSE 0 END) AS processing', [$expired])
            ->selectRaw('SUM(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) AS delayed_jobs', [$timestamp])
            ->selectRaw('SUM(CASE WHEN attempts >= 1 AND (reserved_at IS NULL OR reserved_at <= ?) THEN 1 ELSE 0 END) AS retrying', [$expired])
            ->selectRaw('MIN(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN available_at END) AS oldest_available', [$timestamp])
            ->selectRaw('MIN(CASE WHEN reserved_at IS NOT NULL AND reserved_at <= ? THEN reserved_at END) AS oldest_expired', [$expired])
            ->first();

        $failed = $this->failedCount($storage, $queue);
        $oldest = collect([$row->oldest_available, $row->oldest_expired !== null ? (int) $row->oldest_expired + $retryAfter : null])
            ->filter(fn ($v) => $v !== null)
            ->min();

        $values = [
            'connection' => $connection,
            'queue' => $queue,
            'storage_key' => $storage,
            'available' => true,
            'pending_count' => (int) $row->available_now + (int) $row->expired_reserved,
            'processing_count' => (int) $row->processing,
            'expired_reservation_count' => (int) $row->expired_reserved,
            'delayed_count' => (int) $row->delayed_jobs,
            'retrying_count' => (int) $row->retrying,
            'failed_count' => $failed,
            'oldest_pending_seconds' => $oldest !== null ? max(0, $timestamp - (int) $oldest) : null,
            'captured_at' => $capturedAt,
            'metadata' => json_encode([
                'retry_after' => $retryAfter,
                'processing_basis' => 'unexpired_database_reservation',
                'retrying_basis' => 'queued_jobs_with_attempts',
                'failed_count_basis' => $failed === null ? 'failed_jobs_unavailable' : 'retained_failed_jobs_all_connections_sharing_storage',
                'captured_at_exact' => now()->toIso8601String(),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // Atomic: concurrent captures of the same minute update one row.
        DB::table('queue_health_snapshots')->upsert(
            [$values],
            ['connection', 'queue', 'captured_at'],
            array_values(array_diff(array_keys($values), ['connection', 'queue', 'captured_at', 'created_at']))
        );

        return QueueHealthSnapshot::query()
            ->where('connection', $connection)
            ->where('queue', $queue)
            ->where('captured_at', $capturedAt)
            ->firstOrFail();
    }

    /** Records an unavailable measurement (metrics NULL, never zero). */
    public function captureUnavailable(string $connection, string $queue, string $reason): void
    {
        $now = now();

        DB::table('queue_health_snapshots')->upsert([[
            'connection' => $connection,
            'queue' => $queue,
            'storage_key' => $this->storageKey($connection),
            'available' => false,
            'pending_count' => null,
            'processing_count' => null,
            'delayed_count' => null,
            'failed_count' => null,
            'expired_reservation_count' => null,
            'retrying_count' => null,
            'oldest_pending_seconds' => null,
            'captured_at' => $now->copy()->startOfMinute(),
            'metadata' => json_encode(['unavailable_reason' => $reason]),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['connection', 'queue', 'captured_at'], [
            'available', 'pending_count', 'processing_count', 'delayed_count', 'failed_count',
            'expired_reservation_count', 'retrying_count', 'oldest_pending_seconds', 'metadata', 'updated_at',
        ]);
    }

    private function failedCount(string $storage, string $queue): ?int
    {
        try {
            $failed = config('queue.failed', []);
            $connection = DB::connection($failed['database'] ?? null);
            $table = $failed['table'] ?? 'failed_jobs';

            if (!$connection->getSchemaBuilder()->hasTable($table)) {
                return null;
            }

            return $connection->table($table)
                ->whereIn('connection', $this->connectionsSharing($storage))
                ->where('queue', $queue)
                ->count();
        } catch (Throwable $e) {
            return null;
        }
    }
}
