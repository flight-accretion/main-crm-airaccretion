<?php

namespace App\Services\WhatsApp;

use App\Models\User;
use App\Models\UserType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Customer WhatsApp opt-out (Sales channel).
 *
 * Disabled by default (WHATSAPP_AI_OPT_OUT_ENABLED). Policy switches D1-D5 in
 * config('whatcrm.opt_out_policy') hold the RECOMMENDED values pending owner
 * confirmation; they are not final policy until confirmed.
 *
 * - Detection is conservative: only a whole short message that is an opt-out
 *   request ("stop", "unsubscribe", "message mat bhejo", "मैसेज मत भेजो" ...).
 *   "Not interested" or "non-stop flight" are not opt-outs.
 * - State lives on whatsapp_contacts; every opt-out and restoration is an
 *   append-only whatsapp_consent_events row.
 * - Suppression is enforced at the single AI send gate (claimSend), so queued
 *   batches, follow-ups, catalog cards and acknowledgements are refused at
 *   send time, not only when queued.
 * - Restoration only by authorised staff with a recorded consent note (D5).
 */
class WhatsAppOptOutService
{
    public const PURPOSE_AI_SALES = 'ai_sales';

    public const PURPOSE_AI_FOLLOWUP = 'ai_followup';

    public const PURPOSE_ASSIGNMENT_NOTICE = 'assignment_notice';

    public const PURPOSE_REVIEW_REQUEST = 'review_request';

    public const PURPOSE_PROMOTIONAL = 'promotional';

    public const PURPOSE_TRANSACTIONAL = 'transactional';

    public const EVENT_OPTED_OUT = 'opted_out';

    public const EVENT_RESTORED = 'restored';

    /** Roles allowed to restore promotional messaging (D5). */
    public const RESTORE_ROLES = [UserType::SUPER_ADMIN, UserType::ADMIN, UserType::OWNER, UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER];

    private const PATTERNS = [
        // English
        '/^(?:please |pls |plz |kindly )?(?:stop|unsubscribe|opt ?out|stop all|stop it|stop now|stop messag(?:e|es|ing)(?: me)?|stop sending(?: me)?(?: (?:messages|msgs|these))?|stop texting(?: me)?|stop contacting(?: me)?|(?:do not|dont|don t) (?:message|msg|text|contact|whatsapp) me(?: again| anymore)?|no more messages|remove me(?: from (?:your|the|this) list)?|unsubscribe me)(?: please| pls| plz| thanks| thank you)?$/u',
        // Hinglish
        '/^(?:please |pls |plz )?(?:mujhe |muje )?(?:(?:message|messages|msg|msgs|sms|whatsapp) )?(?:mat|na|naa|nahi) (?:bhejo|bhejna|bhejiye|bheje|karo|karna|kijiye|kare)(?: please| pls| plz)?$/u',
        '/^(?:please |pls |plz )?(?:(?:message|messages|msg|msgs) )?(?:band|bnd|bandh) (?:karo|kar do|kardo|kijiye|karein)(?: please| pls| plz)?$/u',
        '/^(?:please |pls |plz )?(?:dobara|dubara|phir se|fir se|aage se) (?:message|msg) (?:mat|na) (?:karna|karo|bhejna|bhejo)(?: please| pls| plz)?$/u',
        '/^(?:unsubscribe|stop) (?:kar do|kardo|karo|kijiye)(?: please| pls| plz)?$/u',
        // Hindi (Devanagari)
        '/^(?:कृपया )?(?:मुझे )?(?:मैसेज|मेसेज|संदेश|मैसेजेस) (?:मत|ना|न) (?:भेजो|भेजें|भेजिए|भेजना|करो|करें|करना)$/u',
        '/^(?:कृपया )?(?:मैसेज |मेसेज |संदेश )?बंद (?:करो|करें|कर दो|कीजिए)$/u',
        '/^(?:कृपया )?(?:दोबारा|फिर से) (?:मैसेज|मेसेज|संदेश) (?:मत|ना) (?:भेजना|भेजो|करना|करो)$/u',
    ];

    public static function enabled(): bool
    {
        return filter_var(config('whatcrm.ai_opt_out_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    public function supported(): bool
    {
        try {
            return Schema::hasColumn('whatsapp_contacts', 'marketing_opted_out_at')
                && Schema::hasTable('whatsapp_consent_events');
        } catch (Throwable $exception) {
            return false;
        }
    }

    public function active(): bool
    {
        return self::enabled() && $this->supported();
    }

    public static function policy(string $key): bool
    {
        $defaults = [
            'transactional_allowed' => true,        // D1
            'send_confirmation' => true,            // D2
            'suppress_assignment_notice' => true,   // D3
            'suppress_review_requests' => true,     // D4 (not wired: Review AI is out of scope)
            'restore_requires_staff_consent' => true, // D5
        ];

        return filter_var(config('whatcrm.opt_out_policy.'.$key, $defaults[$key] ?? false), FILTER_VALIDATE_BOOLEAN);
    }

    public function isOptOutRequest(?string $text): bool
    {
        $normalized = $this->normalize((string) $text);

        if ($normalized === '' || mb_strlen($normalized) > 80) {
            return false;
        }

        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $normalized)) {
                return true;
            }
        }

        return false;
    }

    public function isOptedOut(?string $contactId): bool
    {
        if ($contactId === null || $contactId === '' || !$this->active()) {
            return false;
        }

        return DB::table('whatsapp_contacts')
            ->where('id', $contactId)
            ->whereNotNull('marketing_opted_out_at')
            ->exists();
    }

    public function isPhoneOptedOut(?string $phone): bool
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        if (strlen($digits) < 10 || !$this->active()) {
            return false;
        }

        return DB::table('whatsapp_contacts')
            ->whereIn('normalized_phone', array_values(array_unique([substr($digits, -10), $digits])))
            ->whereNotNull('marketing_opted_out_at')
            ->exists();
    }

    /**
     * Whether a message of this purpose may go to the contact. Transactional
     * booking, payment, voucher, refund and service updates stay allowed (D1).
     */
    public function allows(?string $contactId, string $purpose): bool
    {
        if (!$this->isOptedOut($contactId)) {
            return true;
        }

        switch ($purpose) {
            case self::PURPOSE_TRANSACTIONAL:
                return self::policy('transactional_allowed');
            case self::PURPOSE_ASSIGNMENT_NOTICE:
                return !self::policy('suppress_assignment_notice');
            case self::PURPOSE_REVIEW_REQUEST:
                return !self::policy('suppress_review_requests');
            default:
                // AI sales replies, follow-ups, catalog cards and promotions.
                return false;
        }
    }

    /**
     * Records the opt-out once. Returns false when it was already recorded.
     */
    public function recordOptOut(string $contactId, string $source, ?string $messageId = null): bool
    {
        if (!$this->active()) {
            return false;
        }

        return DB::transaction(function () use ($contactId, $source, $messageId) {
            $updated = DB::table('whatsapp_contacts')
                ->where('id', $contactId)
                ->whereNull('marketing_opted_out_at')
                ->update([
                    'marketing_opted_out_at' => now(),
                    'marketing_opt_out_source' => Str::limit($source, 40, ''),
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                return false;
            }

            $this->event($contactId, self::EVENT_OPTED_OUT, $source, $messageId, null, null);
            Log::info('whatsapp.opt_out.recorded', ['contact_id' => $contactId, 'source' => $source]);

            return true;
        }, 3);
    }

    /**
     * Staff restoration after recorded customer consent (D5).
     *
     * @throws \DomainException
     */
    public function restore(string $contactId, User $actor, string $consentNote): void
    {
        if (!$this->active()) {
            throw new \DomainException('Opt-out handling is not active.');
        }

        $role = method_exists($actor, 'authorizationRole') ? $actor->authorizationRole() : null;
        $type = optional($actor->userType)->user_type;

        if (!in_array($role, self::RESTORE_ROLES, true) && !in_array($type, self::RESTORE_ROLES, true)) {
            throw new \DomainException('Only authorised staff can restore promotional messaging.');
        }

        $consentNote = trim($consentNote);

        if (self::policy('restore_requires_staff_consent') && mb_strlen($consentNote) < 10) {
            throw new \DomainException('Record how the customer gave consent (at least 10 characters).');
        }

        DB::transaction(function () use ($contactId, $actor, $consentNote) {
            $updated = DB::table('whatsapp_contacts')
                ->where('id', $contactId)
                ->whereNotNull('marketing_opted_out_at')
                ->update(['marketing_opted_out_at' => null, 'marketing_opt_out_source' => null, 'updated_at' => now()]);

            if ($updated !== 1) {
                throw new \DomainException('This contact is not opted out.');
            }

            $this->event($contactId, self::EVENT_RESTORED, 'staff', null, (string) $actor->id, mb_substr($consentNote, 0, 2000));
        }, 3);

        Log::info('whatsapp.opt_out.restored', ['contact_id' => $contactId, 'actor_user_id' => $actor->id]);
    }

    private function event(string $contactId, string $event, string $source, ?string $messageId, ?string $actorId, ?string $note): void
    {
        DB::table('whatsapp_consent_events')->insert([
            'id' => (string) Str::uuid(),
            'contact_id' => $contactId,
            'event' => $event,
            'source' => Str::limit($source, 40, ''),
            'message_id' => $messageId,
            'actor_user_id' => $actorId,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    private function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = str_replace(['’', '\''], ' ', $text);
        // Punctuation, emoji and symbols become spaces; letters (incl. Devanagari marks) stay.
        $text = preg_replace('/[^\p{L}\p{M}\p{N}\s]+/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
