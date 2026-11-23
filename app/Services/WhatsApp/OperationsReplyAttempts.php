<?php

namespace App\Services\WhatsApp;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class OperationsReplyAttempts
{
    public const UNCONFIRMED = 'OPERATIONS_REPLY_UNCONFIRMED';

    public function send(string $id, string $conversationId, string $actorId, array $payload, Closure $send): array
    {
        $id = strtolower($id);
        ksort($payload);
        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $attempts = DB::table('operations_whatsapp_reply_attempts');

        // Commit the claim before calling the provider. If the worker loses the
        // response, the same request must never submit a second message.
        $claimed = $attempts->insertOrIgnore([
            'id' => $id,
            'conversation_id' => $conversationId,
            'actor_id' => $actorId,
            'payload_sha256' => $fingerprint,
            'created_at' => now(),
        ]);

        if (!$claimed) {
            $attempt = $attempts->where('id', $id)->first();
            if (!$attempt || $attempt->conversation_id !== $conversationId
                || $attempt->actor_id !== $actorId || !hash_equals($attempt->payload_sha256, $fingerprint)) {
                return ['success' => false, 'http_status' => 409, 'message' => 'This reply request ID is already in use.'];
            }

            return $attempt->result === null
                ? $this->unconfirmed()
                : json_decode($attempt->result, true, 512, JSON_THROW_ON_ERROR);
        }

        try {
            $result = $send();
            if ($result['success']) {
                $result = ['success' => true, 'http_status' => 200, 'crm_message_id' => $result['crm_message_id']];
            } elseif (($result['code'] ?? null) === 'CUSTOMER_WINDOW_CLOSED') {
                $result = [
                    'success' => false,
                    'http_status' => 422,
                    'code' => 'CUSTOMER_WINDOW_CLOSED',
                    'message' => 'The 24-hour customer service window is closed.',
                    'customer_window' => $result['customer_window'],
                ];
            } elseif (in_array($result['http_status'], [400, 401, 403, 404, 413, 415, 422, 429], true)) {
                $result = ['success' => false, 'http_status' => 422, 'message' => 'The WhatsApp provider rejected this reply.'];
            } else {
                $result = $this->unconfirmed();
            }
        } catch (InvalidArgumentException $exception) {
            $result = ['success' => false, 'http_status' => 422, 'message' => $exception->getMessage()];
        } catch (Throwable $exception) {
            Log::warning('Operations WhatsApp reply outcome unconfirmed', [
                'request_id' => $id,
                'exception_type' => get_class($exception),
            ]);
            $result = $this->unconfirmed();
        }

        $attempts->where('id', $id)->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]);

        return $result;
    }

    private function unconfirmed(): array
    {
        return [
            'success' => false,
            'http_status' => 409,
            'code' => self::UNCONFIRMED,
            'message' => 'Reply delivery is unconfirmed. Check the conversation before sending again.',
        ];
    }
}
