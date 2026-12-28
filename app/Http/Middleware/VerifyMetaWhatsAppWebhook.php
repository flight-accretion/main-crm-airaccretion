<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Meta WhatsApp Cloud API webhook guard.
 *
 * Disabled endpoints answer 404. The GET subscription handshake must present
 * the configured verify token; every POST must carry a valid
 * X-Hub-Signature-256 (HMAC-SHA256 of the raw body with the app secret).
 */
class VerifyMetaWhatsAppWebhook
{
    public function handle(Request $request, Closure $next)
    {
        if (!filter_var(config('meta_whatsapp.webhook_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            abort(404);
        }

        if ($request->isMethod('get')) {
            $expected = trim((string) config('meta_whatsapp.webhook_verify_token'));
            $given = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));

            if ($expected === '' || $request->query('hub_mode', $request->query('hub.mode')) !== 'subscribe' || !hash_equals($expected, $given)) {
                abort(403);
            }

            return $next($request);
        }

        $secret = (string) config('meta_whatsapp.app_secret');
        $header = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret === '' || !str_starts_with($header, 'sha256=')) {
            abort(403);
        }

        $computed = hash_hmac('sha256', $request->getContent(), $secret);

        if (!hash_equals($computed, substr($header, 7))) {
            abort(403);
        }

        return $next($request);
    }
}
