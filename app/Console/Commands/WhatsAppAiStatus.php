<?php

namespace App\Console\Commands;

use App\Models\WhatsAppAiAgentSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only operational snapshot of the WhatsApp AI pipeline. Prints counts
 * and timestamps only: no message bodies, phone numbers or secrets.
 */
class WhatsAppAiStatus extends Command
{
    protected $signature = 'whatsapp:ai-status {--hours=24 : Look-back window for counters}';

    protected $description = 'Show WhatsApp AI processing, delivery, handoff and knowledge status (read-only).';

    public function handle(): int
    {
        $since = now()->subHours(max(1, (int) $this->option('hours')));
        $status = ['window_since' => $since->toIso8601String()];

        if (Schema::hasTable('whatsapp_ai_agent_settings')) {
            $setting = WhatsAppAiAgentSetting::active();
            $status['global_ai_enabled'] = (bool) $setting->enabled;
            $status['auto_reply_enabled'] = (bool) $setting->auto_reply_enabled;
            $status['ai_ready'] = $setting->isReady();
        }

        if (Schema::hasTable('whatsapp_ai_reply_batches')) {
            $batches = DB::table('whatsapp_ai_reply_batches');
            $status['batches_pending_now'] = (clone $batches)->where('status', 'pending')->count();
            $status['batches_processing_now'] = (clone $batches)->where('status', 'processing')->count();
            $status['batches_by_status'] = (clone $batches)
                ->where('created_at', '>=', $since)
                ->select('status', DB::raw('count(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status');

            if (Schema::hasColumn('whatsapp_ai_reply_batches', 'delivery_status')) {
                $status['deliveries_by_status'] = (clone $batches)
                    ->where('created_at', '>=', $since)
                    ->whereNotNull('delivery_status')
                    ->select('delivery_status', DB::raw('count(*) as total'))
                    ->groupBy('delivery_status')
                    ->pluck('total', 'delivery_status');
                $status['uncertain_deliveries_needing_review'] = (clone $batches)
                    ->where('delivery_status', 'uncertain')
                    ->count();
            }

            if (Schema::hasColumn('whatsapp_ai_reply_batches', 'batch_type')) {
                $status['followups_sent'] = (clone $batches)
                    ->where('created_at', '>=', $since)
                    ->where('batch_type', 'inactivity_followup')
                    ->where('status', 'sent')
                    ->count();
            }

            $latencies = (clone $batches)
                ->where('created_at', '>=', $since)
                ->where('status', 'sent')
                ->whereNotNull('processed_at')
                ->get(['created_at', 'processed_at'])
                ->map(fn ($row) => strtotime($row->processed_at) - strtotime($row->created_at))
                ->filter(fn ($seconds) => $seconds >= 0)
                ->sort()
                ->values();

            $status['reply_latency_seconds'] = $latencies->isEmpty()
                ? null
                : [
                    'samples' => $latencies->count(),
                    'median' => $latencies[(int) floor(($latencies->count() - 1) / 2)],
                    'p90' => $latencies[(int) floor(($latencies->count() - 1) * 0.9)],
                    'note' => 'batch creation to provider acceptance; includes the 2-10 s buffer',
                ];
        }

        if (
            Schema::hasTable('whatsapp_conversations')
            && Schema::hasColumn('whatsapp_conversations', 'handoff_reason')
        ) {
            $status['handoffs_by_reason'] = DB::table('whatsapp_conversations')
                ->where('human_handoff_at', '>=', $since)
                ->select('handoff_reason', DB::raw('count(*) as total'))
                ->groupBy('handoff_reason')
                ->pluck('total', 'handoff_reason');
        }

        if (Schema::hasTable('ai_knowledge_sources')) {
            $status['knowledge_sources'] = DB::table('ai_knowledge_sources')
                ->select('sync_status', DB::raw('count(*) as total'), DB::raw('max(last_success_at) as last_success_at'))
                ->groupBy('sync_status')
                ->get();
            $status['knowledge_items_published'] = DB::table('ai_knowledge_items')
                ->where('is_active', true)
                ->where('approval_status', 'approved')
                ->count();
            $status['knowledge_items_stale'] = DB::table('ai_knowledge_items')
                ->where('is_active', true)
                ->where('verified_at', '<', now()->subHours(max(1, (int) config('whatcrm.ai_knowledge_max_age_hours', 72))))
                ->count();
        } else {
            $status['knowledge'] = 'ai_knowledge tables not migrated';
        }

        $status['knowledge_consumption_enabled'] = filter_var(config('whatcrm.ai_knowledge_consumption_enabled', true), FILTER_VALIDATE_BOOLEAN);

        if (Schema::hasTable('whatsapp_ai_reply_batches')) {
            $status['in_flight_overrides'] = DB::table('whatsapp_ai_reply_batches')
                ->where('updated_at', '>=', $since)
                ->where('error', 'like', 'In-flight AI message accepted%')
                ->count();
        }

        $status['token_usage'] = $this->tokenUsage($since);

        $this->line(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * Provider-REPORTED usage only. Requests without reported usage are counted
     * as "usage_unknown"; their tokens are not added as zero. No cost is shown:
     * the billed amount is only available from the provider.
     */
    private function tokenUsage($since): array
    {
        $note = 'Provider-reported tokens only. usage_unknown_requests had no usage reported (unknown, not zero). No cost estimate is shown; billed cost comes only from the provider.';

        if (!Schema::hasTable('whatsapp_ai_usage_events')) {
            return ['note' => 'whatsapp_ai_usage_events is not migrated: usage unknown. No cost estimate is shown.'];
        }

        $rows = DB::table('whatsapp_ai_usage_events')
            ->where('created_at', '>=', $since)
            ->select('purpose')
            ->selectRaw('SUM(request_count) as requests')
            ->selectRaw('SUM(CASE WHEN usage_reported THEN request_count ELSE 0 END) as usage_reported_requests')
            ->selectRaw('SUM(CASE WHEN usage_reported THEN 0 ELSE request_count END) as usage_unknown_requests')
            ->selectRaw('SUM(input_tokens) as input_tokens')
            ->selectRaw('SUM(output_tokens) as output_tokens')
            ->selectRaw('SUM(total_tokens) as total_tokens')
            ->selectRaw("SUM(CASE WHEN outcome = 'truncated' THEN 1 ELSE 0 END) as truncated")
            ->selectRaw("SUM(CASE WHEN outcome = 'failed' THEN 1 ELSE 0 END) as failed")
            ->selectRaw('AVG(latency_ms) as average_latency_ms')
            ->groupBy('purpose')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->purpose => [
                'requests' => (int) $row->requests,
                'usage_reported_requests' => (int) $row->usage_reported_requests,
                'usage_unknown_requests' => (int) $row->usage_unknown_requests,
                'input_tokens' => $row->input_tokens === null ? null : (int) $row->input_tokens,
                'output_tokens' => $row->output_tokens === null ? null : (int) $row->output_tokens,
                'total_tokens' => $row->total_tokens === null ? null : (int) $row->total_tokens,
                'truncated' => (int) $row->truncated,
                'failed' => (int) $row->failed,
                'average_latency_ms' => $row->average_latency_ms === null ? null : (int) round((float) $row->average_latency_ms),
            ]]);

        return ['note' => $note, 'by_purpose' => $rows];
    }
}
