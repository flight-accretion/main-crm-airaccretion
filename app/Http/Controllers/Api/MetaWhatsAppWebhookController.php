<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp\MetaCloud\MetaWhatsAppWebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meta WhatsApp Cloud API webhook (Sales number). Guarded by
 * VerifyMetaWhatsAppWebhook; disabled unless configured and approved.
 */
class MetaWhatsAppWebhookController extends Controller
{
    public function verify(Request $request)
    {
        return response((string) $request->query('hub_challenge', $request->query('hub.challenge', '')), 200)
            ->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, MetaWhatsAppWebhookService $service)
    {
        $payload = json_decode($request->getContent(), true);

        if (!is_array($payload)) {
            return response()->json(['ok' => false], 400);
        }

        try {
            $counts = $service->handle($payload);
        } catch (Throwable $exception) {
            Log::error('crm.whatsapp.meta_webhook_failed', ['exception' => get_class($exception)]);

            // A non-2xx answer makes Meta redeliver; recorded events stay idempotent.
            return response()->json(['ok' => false], 500);
        }

        return response()->json(['ok' => true, 'outcomes' => $counts]);
    }
}
