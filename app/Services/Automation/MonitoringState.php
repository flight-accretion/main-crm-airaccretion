<?php

namespace App\Services\Automation;

use Illuminate\Support\Facades\DB;

/** Small key/value store (automation_monitoring_state) for monitoring bookkeeping. */
class MonitoringState
{
    public function __construct(private MonitoringGuard $guard)
    {
    }

    public function get(string $key, $default = null)
    {
        return $this->guard->run(['automation_monitoring_state'], function () use ($key, $default) {
            $value = DB::table('automation_monitoring_state')->where('state_key', $key)->value('state_value');

            return $value === null ? $default : json_decode($value, true);
        }, $default, 'state.get');
    }

    public function put(string $key, $value): void
    {
        $this->guard->run(['automation_monitoring_state'], function () use ($key, $value) {
            $now = now();
            DB::table('automation_monitoring_state')->upsert([[
                'state_key' => $key,
                'state_value' => json_encode($value),
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['state_key'], ['state_value', 'updated_at']);
        }, null, 'state.put');
    }

    /** Store only if absent (first value wins); returns the stored value. */
    public function remember(string $key, $value)
    {
        return $this->guard->run(['automation_monitoring_state'], function () use ($key, $value) {
            $now = now();
            DB::table('automation_monitoring_state')->insertOrIgnore([
                'state_key' => $key,
                'state_value' => json_encode($value),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return json_decode(DB::table('automation_monitoring_state')->where('state_key', $key)->value('state_value'), true);
        }, $value, 'state.remember');
    }
}
