<?php

namespace App\Console\Commands;

use App\Models\AiAgent;
use App\Models\WhatsAppAiAgentSetting;
use App\Services\WhatsApp\WhatsAppAiSalesPrompt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backup, inspection and rollback of the WhatsApp Sales Agent prompt saved in
 * Admin > AI Agents. Only the WhatsApp agent linked to the Sales AI setting is
 * touched; Lead Scoring, Review agents and AI Model Profiles never are.
 *
 *   php artisan whatsapp:ai-prompt status
 *   php artisan whatsapp:ai-prompt backup
 *   php artisan whatsapp:ai-prompt restore --file=<backup.json> --force
 *
 * A restore first backs up the current prompt, and checks the backup's
 * checksum and agent ID before writing.
 */
class WhatsAppAiPromptBackup extends Command
{
    protected $signature = 'whatsapp:ai-prompt
        {action : status | backup | restore}
        {--file= : Backup file to restore (from storage/app/ai-prompt-backups)}
        {--force : Required to write during restore}';

    protected $description = 'Back up, inspect or restore the WhatsApp Sales Agent prompt (Admin > AI Agents).';

    public function handle(): int
    {
        $setting = WhatsAppAiAgentSetting::active();
        $agent = $setting->ai_agent_id ? AiAgent::query()->find($setting->ai_agent_id) : null;

        switch ((string) $this->argument('action')) {
            case 'status':
                return $this->status($setting, $agent);
            case 'backup':
                $this->info('Backup: '.$this->backup($setting, $agent));

                return self::SUCCESS;
            case 'restore':
                return $this->restore($setting, $agent);
        }

        $this->error('Unknown action. Use status, backup or restore.');

        return self::FAILURE;
    }

    private function status(WhatsAppAiAgentSetting $setting, ?AiAgent $agent): int
    {
        $override = WhatsAppAiSalesPrompt::selectedVersion();
        $business = $override !== null
            ? 'versioned_override:'.$override
            : ($agent ? 'admin_agent_prompt' : 'legacy_setting_prompt');

        $this->table(['Layer', 'Value'], [
            ['Business prompt source', $business],
            ['WhatsApp agent', $agent ? $agent->name.' ['.$agent->id.']' : 'none linked'],
            ['Agent prompt length', $agent ? mb_strlen((string) $agent->prompt).' chars' : '-'],
            ['Agent prompt sha256', $agent ? hash('sha256', (string) $agent->prompt) : '-'],
            ['Agent prompt last saved', $agent ? (string) $agent->updated_at : '-'],
            ['CRM safeguards', WhatsAppAiSalesPrompt::safeguardsVersion()],
            ['Response contract', 'added by Laravel to every request'],
        ]);

        return self::SUCCESS;
    }

    private function backup(WhatsAppAiAgentSetting $setting, ?AiAgent $agent): string
    {
        $dir = (string) (config('whatcrm.ai_prompt_backup_path') ?: storage_path('app/ai-prompt-backups'));

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $payload = [
            'schema' => 1,
            'created_at' => now()->toIso8601String(),
            'ai_agent_id' => $agent ? (string) $agent->id : null,
            'ai_agent_name' => $agent ? (string) $agent->name : null,
            'agent_prompt' => $agent ? (string) $agent->prompt : null,
            'agent_prompt_sha256' => $agent ? hash('sha256', (string) $agent->prompt) : null,
            'agent_updated_at' => $agent ? (string) $agent->updated_at : null,
            'setting_prompt' => (string) $setting->prompt,
            'setting_prompt_sha256' => hash('sha256', (string) $setting->prompt),
        ];

        $path = $dir.'/whatsapp-sales-prompt-'.now()->format('Ymd-His').'-'.substr((string) $payload['agent_prompt_sha256'], 0, 8).'.json';
        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    private function restore(WhatsAppAiAgentSetting $setting, ?AiAgent $agent): int
    {
        $file = (string) $this->option('file');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !is_string($data['agent_prompt'] ?? null)) {
            $this->error('Not a WhatsApp prompt backup file.');

            return self::FAILURE;
        }

        if (hash('sha256', $data['agent_prompt']) !== ($data['agent_prompt_sha256'] ?? null)) {
            $this->error('Checksum mismatch: the backup file was changed. Nothing restored.');

            return self::FAILURE;
        }

        if (!$agent || (string) $agent->id !== (string) $data['ai_agent_id']) {
            $this->error('The backup belongs to another agent than the one linked to WhatsApp Sales. Nothing restored.');

            return self::FAILURE;
        }

        $this->line('Current: '.mb_strlen((string) $agent->prompt).' chars, sha256 '.hash('sha256', (string) $agent->prompt));
        $this->line('Backup:  '.mb_strlen($data['agent_prompt']).' chars, sha256 '.$data['agent_prompt_sha256'].' (saved '.$data['agent_updated_at'].')');

        if (!$this->option('force')) {
            $this->warn('Dry run. Add --force to restore.');

            return self::SUCCESS;
        }

        $this->info('Current prompt backed up first: '.$this->backup($setting, $agent));

        DB::transaction(function () use ($agent, $data) {
            AiAgent::query()->whereKey($agent->id)->lockForUpdate()->first()
                ->forceFill(['prompt' => $data['agent_prompt']])
                ->save();
        });

        $this->info('Restored. The next AI reply uses the restored prompt.');

        return self::SUCCESS;
    }
}
