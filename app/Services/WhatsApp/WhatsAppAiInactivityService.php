<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAiAgentSetting;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppAiEligibilityService;
use App\Services\WhatsAppAiReplyService;
use App\Services\WhatsAppOpenAiClient;
use App\Services\WhatsAppPreLeadHandoffService;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ten-minute inactivity rule for AI-owned WhatsApp pre-lead conversations.
 *
 * - The clock is whatsapp_conversations.last_conversation_activity_at, which is
 *   written only by meaningful (non-duplicate) inbound customer messages.
 *   AI replies and this follow-up never move it.
 * - At most ONE contextual AI follow-up per customer activity cycle
 *   (identified by activity_version), sent after followup_minutes and before
 *   the handoff deadline.
 * - At the deadline the conversation is handed to a human. Eligibility and the
 *   deadline are rechecked under the conversation row lock before handoff.
 */
class WhatsAppAiInactivityService
{
    private WhatsAppAiEligibilityService $eligibility;

    private WhatsAppPreLeadHandoffService $handoffService;

    private WhatsAppOpenAiClient $openAi;

    private WhatsAppAiReplyService $replyService;

    public function __construct(
        WhatsAppAiEligibilityService $eligibility,
        WhatsAppPreLeadHandoffService $handoffService,
        WhatsAppOpenAiClient $openAi,
        WhatsAppAiReplyService $replyService
    ) {
        $this->eligibility = $eligibility;
        $this->handoffService = $handoffService;
        $this->openAi = $openAi;
        $this->replyService = $replyService;
    }

    public static function handoffMinutes(): int
    {
        return max(1, (int) config('whatcrm.ai_inactivity_handoff_minutes', 10));
    }

    public static function legacyWindowHours(): int
    {
        return max(1, (int) config('whatcrm.ai_inactivity_legacy_window_hours', 24));
    }

    public static function followupMinutes(): int
    {
        $minutes = (int) config('whatcrm.ai_inactivity_followup_minutes', 5);

        return max(1, min($minutes, self::handoffMinutes() - 1));
    }

    public function supportsFollowups(): bool
    {
        return Schema::hasTable('whatsapp_conversations')
            && Schema::hasColumn('whatsapp_conversations', 'ai_followup_activity_version')
            && Schema::hasColumn('whatsapp_conversations', 'activity_version')
            && Schema::hasColumn('whatsapp_conversations', 'last_ai_message_at')
            && Schema::hasTable('whatsapp_ai_reply_batches')
            && Schema::hasColumn('whatsapp_ai_reply_batches', 'batch_type')
            && Schema::hasColumn('whatsapp_ai_reply_batches', 'delivery_status');
    }

    public function sendDueFollowups(int $limit = 25): array
    {
        $summary = ['followups_sent' => 0, 'followups_skipped' => 0, 'followups_failed' => 0];

        if (
            !filter_var(config('whatcrm.ai_inactivity_followup_enabled', true), FILTER_VALIDATE_BOOLEAN)
            || !$this->supportsFollowups()
        ) {
            return $summary + ['followups' => 'disabled_or_unsupported'];
        }

        $setting = WhatsAppAiAgentSetting::active();

        if (!$setting->isReady()) {
            return $summary + ['followups' => 'ai_disabled_or_not_configured'];
        }

        $now = now();
        $followupCutoff = $now->copy()->subMinutes(self::followupMinutes());
        $handoffCutoff = $now->copy()->subMinutes(self::handoffMinutes());

        $candidates = $this->eligibleFollowupQuery($followupCutoff, $handoffCutoff)
            ->orderBy('last_conversation_activity_at')
            ->limit(max(1, $limit))
            ->pluck('id');

        foreach ($candidates as $conversationId) {
            try {
                $result = $this->sendFollowup((string) $conversationId, $setting);
                $summary['followups_' . $result]++;
            } catch (Throwable $exception) {
                $summary['followups_failed']++;

                Log::error('whatsapp.ai.followup_failed', [
                    'conversation_id' => $conversationId,
                    'error' => SecretRedactor::message($exception),
                ]);
            }
        }

        return $summary;
    }

    /**
     * @return string sent|skipped|failed
     */
    public function sendFollowup(string $conversationId, ?WhatsAppAiAgentSetting $setting = null): string
    {
        $setting = $setting ?: WhatsAppAiAgentSetting::active();
        $now = now();
        $followupCutoff = $now->copy()->subMinutes(self::followupMinutes());
        $handoffCutoff = $now->copy()->subMinutes(self::handoffMinutes());

        $claim = DB::transaction(function () use ($conversationId, $followupCutoff, $handoffCutoff) {
            $locked = WhatsAppConversation::query()
                ->whereKey($conversationId)
                ->lockForUpdate()
                ->first();

            if (
                !$locked
                || !$this->eligibleFollowupQuery($followupCutoff, $handoffCutoff)->whereKey($conversationId)->exists()
                || !$this->eligibility->canAiOwn($locked)
            ) {
                return null;
            }

            $activityVersion = (int) $locked->activity_version;

            // Claim this activity cycle's one follow-up before any AI call, so a
            // failed or concurrent attempt can never produce a second follow-up.
            $locked->ai_followup_activity_version = $activityVersion;
            $locked->save();

            $batch = WhatsAppAiReplyBatch::create([
                'conversation_id' => $locked->id,
                'status' => 'processing',
                'batch_type' => 'inactivity_followup',
                'process_after' => now(),
                'locked_at' => now(),
                'message_ids' => [],
            ]);

            return ['batch' => $batch, 'activity_version' => $activityVersion];
        }, 3);

        if (!$claim) {
            return 'skipped';
        }

        /** @var WhatsAppAiReplyBatch $batch */
        $batch = $claim['batch'];

        try {
            $conversation = WhatsAppConversation::query()
                ->with(['contact', 'lead', 'assignedUser'])
                ->findOrFail($conversationId);

            $context = WhatsAppMessage::query()
                ->where('conversation_id', $conversationId)
                ->orderByDesc('message_at')
                ->orderByDesc('created_at')
                ->limit($setting->contextMessageLimit())
                ->get()
                ->reverse()
                ->values();

            $aiResult = $this->openAi->generateFollowup($setting, $conversation, $context);
        } catch (Throwable $exception) {
            app(WhatsAppAiUsageRecorder::class)->record('followup', ['usage' => ['reported' => false], 'outcome' => 'failed'], $batch->id, $conversationId);
            $this->closeBatch($batch, 'failed', SecretRedactor::message($exception));
            throw $exception;
        }

        app(WhatsAppAiUsageRecorder::class)->record(
            'followup',
            (array) ($aiResult['_usage'] ?? ['usage' => ['reported' => false], 'outcome' => 'completed']),
            $batch->id,
            $conversationId
        );

        if (!($aiResult['output_valid'] ?? false) || !data_get($aiResult, 'reply_guard.valid', false)) {
            $this->closeBatch(
                $batch,
                'skipped',
                'Follow-up rejected: ' . ($aiResult['reply_guard']['reason'] ?? 'invalid_output')
            );

            return 'skipped';
        }

        $delivery = $this->replyService->claimAndDeliver(
            $batch,
            (string) $aiResult['reply'],
            $claim['activity_version']
        );

        if ($delivery === 'accepted') {
            $this->closeBatch($batch, 'sent');
            DB::table('whatsapp_conversations')
                ->where('id', $conversationId)
                ->update([
                    'ai_followup_sent_at' => now(),
                    'last_ai_message_at' => now(),
                ]);

            return 'sent';
        }

        if ($delivery === 'rejected') {
            $this->closeBatch($batch, 'skipped', 'Follow-up rejected: unresolved_placeholder');

            return 'skipped';
        }

        if ($delivery === 'blocked') {
            $this->closeBatch($batch, 'skipped', 'Follow-up blocked by ownership, kill switch or new customer activity.');

            return 'skipped';
        }

        // not_sent / uncertain were already recorded on the batch by claimAndDeliver.
        return 'failed';
    }

    public function handoffDue(int $limit = 50): array
    {
        $cutoff = now()->subMinutes(self::handoffMinutes());

        $legacyFrom = now()->subHours(self::legacyWindowHours());
        // Current rows: human_handoff_at is NULL. Legacy rows re-entered before
        // re-entry cleared the marker keep an old human_handoff_at; they are
        // included only when the customer wrote AFTER that old handoff and
        // within the legacy window, so dormant history is never mass handed off.
        $conversationIds = WhatsAppConversation::query()
            ->where('conversation_owner', 'AI')
            ->where(function ($query) use ($legacyFrom) {
                $query->whereNull('human_handoff_at')
                    ->orWhere(function ($legacy) use ($legacyFrom) {
                        $legacy->whereColumn('human_handoff_at', '<', 'last_conversation_activity_at')
                            ->where('last_conversation_activity_at', '>=', $legacyFrom);
                    });
            })
            ->whereNotNull('last_conversation_activity_at')
            ->where('last_conversation_activity_at', '<=', $cutoff)
            ->orderBy('last_conversation_activity_at')
            ->limit(max(1, $limit))
            ->pluck('id');

        $processed = 0;

        foreach ($conversationIds as $conversationId) {
            $conversation = WhatsAppConversation::query()->find($conversationId);

            if (!$conversation) {
                continue;
            }

            $lead = $this->handoffService->handoff(
                $conversation,
                [],
                '10_minute_inactivity',
                'P4',
                null,
                function (WhatsAppConversation $locked): bool {
                    // Recheck under the row lock taken by the handoff service:
                    // new customer activity or another handoff wins.
                    $deadline = now()->subMinutes(self::handoffMinutes());
                    $activity = $locked->last_conversation_activity_at;

                    return strtoupper((string) $locked->conversation_owner) === 'AI'
                        && $activity !== null
                        && $activity->lte($deadline)
                        && (
                            $locked->human_handoff_at === null
                            || (
                                $locked->human_handoff_at->lt($activity)
                                && $activity->gte(now()->subHours(self::legacyWindowHours()))
                            )
                        );
                }
            );

            if ($lead) {
                $processed++;
            }
        }

        return ['processed' => $processed];
    }

    private function eligibleFollowupQuery($followupCutoff, $handoffCutoff)
    {
        return WhatsAppConversation::query()
            ->where('channel', 'sales')
            ->where('conversation_owner', 'AI')
            ->whereNotNull('last_conversation_activity_at')
            ->where('last_conversation_activity_at', '<=', $followupCutoff)
            ->where('last_conversation_activity_at', '>', $handoffCutoff)
            // The AI must have answered the customer's latest message: never
            // "follow up" on a customer who is still waiting for a reply.
            ->whereNotNull('last_ai_message_at')
            ->whereColumn('last_ai_message_at', '>=', 'last_conversation_activity_at')
            ->where(function ($query) {
                $query->whereNull('ai_followup_activity_version')
                    ->orWhereColumn('ai_followup_activity_version', '<>', 'activity_version');
            })
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('whatsapp_ai_reply_batches')
                    ->whereColumn('whatsapp_ai_reply_batches.conversation_id', 'whatsapp_conversations.id')
                    ->whereIn('whatsapp_ai_reply_batches.status', ['pending', 'processing']);
            });
    }

    private function closeBatch(WhatsAppAiReplyBatch $batch, string $status, ?string $error = null): void
    {
        WhatsAppAiReplyBatch::query()
            ->whereKey($batch->id)
            ->where('status', 'processing')
            ->update(array_filter([
                'status' => $status,
                'processed_at' => now(),
                // Keep an in-flight override note recorded by the send path.
                'error' => $error,
                'updated_at' => now(),
            ], fn ($value, $key) => $key !== 'error' || $value !== null, ARRAY_FILTER_USE_BOTH));
    }
}
