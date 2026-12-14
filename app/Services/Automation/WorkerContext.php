<?php

namespace App\Services\Automation;

/**
 * Options of the current `queue:work` process, read from argv because
 * Laravel 8 does not expose WorkerOptions to queue events. Worker-level
 * defaults apply only when the job itself defines no limit.
 */
class WorkerContext
{
    private ?array $options = null;

    public function __construct(?array $argv = null)
    {
        if ($argv !== null) {
            $this->options = $this->parse($argv);
        }
    }

    public function isQueueWorker(): bool
    {
        return $this->options()['is_worker'];
    }

    public function maxTries(): ?int
    {
        return $this->options()['tries'];
    }

    public function timeout(): ?int
    {
        return $this->options()['timeout'];
    }

    public function options(): array
    {
        if ($this->options === null) {
            $this->options = $this->parse($_SERVER['argv'] ?? []);
        }

        return $this->options;
    }

    private function parse(array $argv): array
    {
        $isWorker = in_array('queue:work', $argv, true) || in_array('queue:listen', $argv, true);
        $values = ['tries' => null, 'timeout' => null];

        foreach ($argv as $index => $arg) {
            foreach (array_keys($values) as $name) {
                if (str_starts_with((string) $arg, '--' . $name . '=')) {
                    $values[$name] = (int) substr($arg, strlen($name) + 3);
                } elseif ($arg === '--' . $name && isset($argv[$index + 1])) {
                    $values[$name] = (int) $argv[$index + 1];
                }
            }
        }

        // Laravel 8 queue:work defaults: --tries=1, --timeout=60.
        return [
            'is_worker' => $isWorker,
            'tries' => $values['tries'] ?? ($isWorker ? 1 : null),
            'timeout' => $values['timeout'] ?? ($isWorker ? 60 : null),
        ];
    }
}
