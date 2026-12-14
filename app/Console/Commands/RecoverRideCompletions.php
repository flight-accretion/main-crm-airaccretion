<?php

namespace App\Console\Commands;

use App\Models\RideCompletionWork;
use App\Services\Rides\RideCompletionRecovery;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class RecoverRideCompletions extends Command
{
    /** Scheduled passes per completion, including the inline pass made by the completion request. */
    public const MAX_ATTEMPTS = 6;

    /** Minimum minutes between passes, so a running completion request is never raced by the scheduler. */
    public const RETRY_AFTER_MINUTES = 5;

    protected $signature = 'rides:recover-completions
        {--completion= : Recover one first-time completion ID (bypasses the attempt limit)}
        {--limit=25}
        {--pending : List unfinished completion work without changing anything}';

    protected $description = 'Resume unfinished downstream work for saved first-time ride completions';

    public function handle(RideCompletionRecovery $recovery): int
    {
        // Deployment starts the new code before migrations run.
        if (!Schema::hasTable('ride_completion_work')) {
            $this->info('Ride completion work table is not available yet. Nothing to recover.');
            return self::SUCCESS;
        }

        if ($this->option('pending')) {
            return $this->reportPending();
        }

        $selected = $this->option('completion');
        $ids = RideCompletionWork::query()
            ->when($selected, fn ($query) => $query->whereKey($selected), fn ($query) => $this->eligibleForScheduledRetry($query))
            ->orderBy('updated_at')->orderBy('id')->limit(max(1, min(100, (int) $this->option('limit'))))->pluck('id');
        if ($selected && $ids->isEmpty()) {
            $this->error('No first-time completion work found for that ID.');
            return self::FAILURE;
        }

        $failed = false;
        foreach ($ids as $id) {
            $warnings = $recovery->run($id)['completion_warnings'];
            $this->line($id.' '.($warnings ? 'Pending: '.implode(', ', $warnings) : 'Complete'));
            $failed = $failed || (bool) $warnings;
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function eligibleForScheduledRetry(Builder $query): void
    {
        $query->whereNull('finished_at')
            ->where('recovery_attempts', '<', self::MAX_ATTEMPTS)
            ->where('updated_at', '<=', now()->subMinutes(self::RETRY_AFTER_MINUTES))
            // An uncertain Airpoints submission is the only thing left: never retried automatically.
            ->where(fn ($pending) => $pending->whereNull('invoice_done_at')->orWhereNull('review_done_at')
                ->orWhereNull('vendor_done_at')->orWhereNull('airpoints_attempted_at'));
    }

    private function reportPending(): int
    {
        $rows = RideCompletionWork::query()->whereNull('finished_at')->orderBy('created_at')->get()
            ->map(fn (RideCompletionWork $work) => [
                $work->id,
                $work->lead_id,
                $work->ride_id,
                implode(', ', array_keys(array_filter([
                    'invoice' => !$work->invoice_done_at,
                    'review' => !$work->review_done_at,
                    'vendor' => !$work->vendor_done_at,
                    'airpoints' => !$work->airpoints_done_at,
                ]))),
                $work->airpoints_attempted_at ? 'submitted, outcome unconfirmed' : 'not submitted',
                (string) data_get($work->airpoints_result, 'message', ''),
                (int) $work->recovery_attempts,
                (string) $work->updated_at,
            ]);

        $this->table(['Completion', 'Lead', 'Ride', 'Pending steps', 'Airpoints', 'Last Airpoints result', 'Attempts', 'Updated'], $rows->all());
        $this->line($rows->count().' unfinished completion(s).');
        return self::SUCCESS;
    }
}
