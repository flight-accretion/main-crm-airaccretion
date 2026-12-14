<?php

namespace Tests\Support\Automation;

use App\Services\Automation\AutomationOutcomeRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * Test-only job (replaces the removed app/Jobs/AutomationMonitoringTestJob).
 * Never dispatched outside the isolated PostgreSQL QA suite.
 */
class MonitoringProbeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public $tries;

    public $backoff = 0;

    public function __construct(public string $mode = 'success', int $tries = 1)
    {
        $this->tries = $tries;
    }

    public function handle(): void
    {
        switch ($this->mode) {
            case 'failure':
                throw new RuntimeException('Probe permanent failure for customer someone@example.com');
            case 'retry_once':
                if ($this->attempts() === 1) {
                    throw new RuntimeException('Probe temporary failure');
                }
                return;
            case 'release':
                if ($this->attempts() === 1) {
                    $this->release(0);
                }
                return;
            case 'business_failure':
                app(AutomationOutcomeRecorder::class)->failure(
                    'probe_operation',
                    'Probe operation',
                    new \App\Exceptions\AiProviderException('AI provider request failed (402): billing', false, 402),
                    'probe-record-1'
                );
                return;
        }
    }
}
