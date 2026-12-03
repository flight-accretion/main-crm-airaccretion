<?php

namespace App\Services\GoogleChat;

/**
 * Result of importing one Google Chat message into CRM.
 *
 * Callers use it to decide whether an inbox event really delivered a reply,
 * so a skipped reply is never reported as "processed".
 */
class GoogleChatIngestOutcome
{
    public const IMPORTED = 'imported';
    public const UPDATED = 'updated';
    public const DUPLICATE = 'duplicate';
    public const DELETED = 'deleted';
    public const IGNORED = 'ignored';

    public const REASON_INVALID_NAME = 'invalid_name';
    public const REASON_SPACE_NOT_ALLOWED = 'space_not_allowed';
    public const REASON_CRM_ECHO = 'crm_echo';
    public const REASON_NO_THREAD = 'no_thread';
    public const REASON_NOT_HUMAN = 'not_human';
    public const REASON_UNMAPPED_THREAD = 'unmapped_thread';
    public const REASON_NO_SENDER = 'no_sender';
    public const REASON_SENDER_NOT_MEMBER = 'sender_not_member';
    public const REASON_TOMBSTONED = 'tombstoned';
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_REJECTED = 'rejected';
    public const REASON_UNSUPPORTED_EVENT = 'unsupported_event';

    /**
     * Reasons that can clear up on their own shortly after delivery: the thread
     * mapping may still be committing, the sender may have just joined, or
     * Google may not serve a just-published message yet.
     */
    public const TRANSIENT_REASONS = [
        self::REASON_UNMAPPED_THREAD,
        self::REASON_SENDER_NOT_MEMBER,
        self::REASON_NOT_FOUND,
    ];

    public string $status;
    public ?string $reason;
    public string $messageName;

    public function __construct(string $status, string $messageName = '', ?string $reason = null)
    {
        $this->status = $status;
        $this->messageName = $messageName;
        $this->reason = $reason;
    }

    public static function ignored(string $messageName, string $reason): self
    {
        return new self(self::IGNORED, $messageName, $reason);
    }

    public function delivered(): bool
    {
        return in_array($this->status, [self::IMPORTED, self::UPDATED, self::DUPLICATE, self::DELETED], true);
    }

    public function isTransient(): bool
    {
        return $this->status === self::IGNORED && in_array($this->reason, self::TRANSIENT_REASONS, true);
    }

    public function label(): string
    {
        return $this->reason ? $this->status.':'.$this->reason : $this->status;
    }
}
