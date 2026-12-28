<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\WhatsAppAiInactivityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * READ-ONLY diagnostic for FIX-08: AI-owned conversations that still carry an
 * old human_handoff_at marker. Prints counts only (no customer data). Nothing
 * is updated; remediation is a separate, approved step (see ROLLBACK_PLAN.md).
 */
class WhatsAppAiLegacyHandoffDiagnostic extends Command
{
    protected $signature = 'whatsapp:ai-legacy-handoff-diagnostic';

    protected $description = 'Read-only counts of AI-owned WhatsApp conversations with stale handoff markers.';

    public function handle(): int
    {
        if (!Schema::hasTable('whatsapp_conversations') || !Schema::hasColumn('whatsapp_conversations', 'human_handoff_at')) {
            $this->line(json_encode(['status' => 'unsupported_schema']));

            return self::SUCCESS;
        }

        $base = fn () => DB::table('whatsapp_conversations')
            ->where('conversation_owner', 'AI')
            ->whereNotNull('human_handoff_at');
        $window = now()->subHours(WhatsAppAiInactivityService::legacyWindowHours());

        $result = [
            'ai_owned_with_handoff_marker' => $base()->count(),
            'customer_wrote_after_old_handoff' => $base()->whereColumn('human_handoff_at', '<', 'last_conversation_activity_at')->count(),
            'eligible_for_inactivity_handoff_now' => $base()
                ->whereColumn('human_handoff_at', '<', 'last_conversation_activity_at')
                ->where('last_conversation_activity_at', '>=', $window)
                ->where('last_conversation_activity_at', '<=', now()->subMinutes(WhatsAppAiInactivityService::handoffMinutes()))
                ->count(),
            'dormant_outside_window_untouched' => $base()
                ->whereColumn('human_handoff_at', '<', 'last_conversation_activity_at')
                ->where('last_conversation_activity_at', '<', $window)
                ->count(),
            'no_activity_after_old_handoff_untouched' => $base()
                ->where(function ($query) {
                    $query->whereNull('last_conversation_activity_at')
                        ->orWhereColumn('human_handoff_at', '>=', 'last_conversation_activity_at');
                })
                ->count(),
            'legacy_window_hours' => WhatsAppAiInactivityService::legacyWindowHours(),
            'writes_performed' => 0,
        ];

        $this->line(json_encode($result, JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
