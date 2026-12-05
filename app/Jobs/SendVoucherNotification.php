<?php

namespace App\Jobs;

use App\Http\Controllers\SendMessageController;
use App\Mail\VoucherMail;
use App\Models\Voucher;
use App\Services\ActivityAuditService;
use App\Services\VoucherItineraryVersion;
use App\Support\SafeLogContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendVoucherNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;
    public int $timeout = 90;
    public array $backoff = [60, 300, 900];

    public function __construct(
        private string $voucherId,
        private string $channel,
        private array $payload = []
    ) {
    }

    public function handle(SendMessageController $sendMessageController): void
    {
        $voucher = Voucher::findOrFail($this->voucherId);

        try {
            $deliversVoucher = $this->deliversVoucher();
            $attachment = $deliversVoucher ? $this->validateVoucherAttachment($voucher) : null;

            if ($this->channel === 'email') {
                $recipient = $this->payload['recipient'] ?? null;
                Mail::to($recipient)->send(new VoucherMail(
                    $this->payload['template'],
                    $this->payload['subject'],
                    $this->payload['data'] ?? [],
                    $attachment ?? ($this->payload['file'] ?? null)
                ));

                if ($deliversVoucher && in_array($recipient, Mail::failures(), true)) {
                    throw new \RuntimeException('Voucher email recipient was rejected.');
                }
                $this->recordDelivery($voucher, $deliversVoucher, $recipient);
                return;
            }

            if ($this->channel === 'whatsapp') {
                $method = $this->payload['method'] ?? 'sendWhatsAppMessage';
                $args = $this->payload['args'] ?? [];

                if (!method_exists($sendMessageController, $method)) {
                    throw new \RuntimeException('Unsupported voucher WhatsApp sender.');
                }

                $result = $sendMessageController->{$method}(...$args);

                $successKey = $method === 'sendWhatsAppMessage' ? 'result' : 'success';
                if (($deliversVoucher && ($result[$successKey] ?? false) !== true)
                    || (is_array($result) && array_key_exists('success', $result) && !$result['success'])) {
                    throw new \RuntimeException($result['message'] ?? $result['error'] ?? 'Voucher WhatsApp send failed.');
                }

                $recipient = $method === 'sendWhatsAppMessage' ? ($args[3] ?? null) : ($args[0] ?? null);
                $this->recordDelivery($voucher, $deliversVoucher, $recipient);
                return;
            }

            throw new \RuntimeException('Unsupported voucher notification channel.');
        } catch (\Throwable $e) {
            Log::error('voucher_notification.failed', SafeLogContext::exception($e, [
                'voucher_id' => $this->voucherId,
                'channel' => $this->channel,
            ]));

            throw $e;
        }
    }

    private function deliversVoucher(): bool
    {
        $method = $this->payload['method'] ?? 'sendWhatsAppMessage';

        return $this->channel === 'email'
            ? ($this->payload['template'] ?? null) === 'emails.voucher'
            : $method === 'sendWhatsCrmVoucherMessage'
                || ($method === 'sendWhatsAppMessage' && ($this->payload['args'][1] ?? null) === 'customer_whatsapp_msg_0e');
    }

    private function validateVoucherAttachment(Voucher $voucher): string
    {
        $version = $this->payload['itinerary_version'] ?? null;
        $path = $this->payload['pdf_path'] ?? '';
        $digest = $this->payload['pdf_sha256'] ?? null;
        $refresh = 'Regenerate and resend the voucher.';
        if (!is_string($version) || !$voucher->lead || !hash_equals(VoucherItineraryVersion::forLead($voucher->lead), $version)
            || ($voucher->lead->activeVoucherRideSegments->isEmpty() && $voucher->lead->rideSegments()->cancelled()->exists())) {
            throw new \DomainException('Voucher itinerary changed or cannot be verified. ' . $refresh);
        }

        $prefix = 'vouchers/voucher-' . $voucher->id . '-';
        $suffix = substr($path, strlen($prefix));
        if (!str_starts_with($path, $prefix) || !preg_match('/^[a-f0-9-]{36}\.pdf$/D', $suffix)) {
            throw new \DomainException('Voucher attachment path cannot be verified. ' . $refresh);
        }

        $localPath = storage_path('app/public/' . $path);
        $storedDigest = is_file($localPath) && is_readable($localPath) ? hash_file('sha256', $localPath) : false;
        if (!is_string($digest) || $storedDigest === false || !hash_equals($storedDigest, $digest)) {
            throw new \DomainException('Voucher attachment changed or is missing. ' . $refresh);
        }

        if ($this->channel === 'whatsapp') {
            $method = $this->payload['method'] ?? 'sendWhatsAppMessage';
            $args = $this->payload['args'] ?? [];
            $url = $method === 'sendWhatsAppMessage' ? ($args[4] ?? '') : ($args[2] ?? '');
            if (!str_ends_with(parse_url($url, PHP_URL_PATH) ?: '', '/storage/' . $path)
                || ($method === 'sendWhatsAppMessage' && (int) ($args[0] ?? 0) !== 2)) {
                throw new \DomainException('Voucher attachment URL cannot be verified. ' . $refresh);
            }
        }

        return $localPath;
    }

    private function markVoucherCustomerSent(Voucher $voucher, string $via): void
    {
        Voucher::query()
            ->where('id', $voucher->id)
            ->whereNull('customer_sent_at')
            ->update([
                'customer_sent_at' => now(),
                'customer_sent_by' => $voucher->operation_team_user_id ?: $voucher->created_by,
                'customer_sent_via' => $via,
                'updated_at' => now(),
            ]);
    }

    private function recordDelivery(Voucher $voucher, bool $deliversVoucher, ?string $recipient): void
    {
        if ($deliversVoucher) {
            $this->markVoucherCustomerSent($voucher, $this->channel);
        }

        app(ActivityAuditService::class)->record(
            'voucher',
            ($deliversVoucher ? 'sent_' : 'registration_link_sent_') . $this->channel,
            $voucher,
            [],
            [
                'recipient' => $recipient,
                ($deliversVoucher ? 'customer_sent_at' : 'registration_link_sent_at') => now(),
            ],
            [
                'lead_id' => $voucher->lead_id,
                'client_id' => $voucher->lead?->client_id,
                'channel' => $this->channel,
            ]
        );
    }
}
