<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class AutomationMonitoringTestJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $tries = 2;

    public $timeout = 15;

    public $backoff = 5;

    public string $mode;

    public function __construct(
        string $mode = 'success'
    ) {
        $this->mode = $mode;
    }

    public function handle(): void
    {
        if ($this->mode === 'failure') {
            throw new RuntimeException(
                'Automation monitoring test failure'
            );
        }

        if (
            $this->mode === 'retry'
            && $this->attempts() === 1
        ) {
            throw new RuntimeException(
                'Automation monitoring temporary failure'
            );
        }

        if (
            $this->mode === 'release'
            && $this->attempts() === 1
        ) {
            $this->release(5);

            return;
        }
    }
}