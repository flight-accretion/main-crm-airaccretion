<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessGoogleChatEvent;
use App\Models\GoogleChatEvent;
use App\Models\GoogleChatSubscription;
use App\Models\LeadChatConversation;
use App\Services\GoogleChat\GoogleChatPushVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;

class GoogleChatPubSubController extends Controller
{
    public function handle(Request $request, GoogleChatPushVerifier $verifier)
    {
        $verifier->verify((string) $request->bearerToken());
        abort_unless(config('services.google_chat.enabled'), 503);
        $request->validate([
            'message.messageId' => 'required|string|max:255',
            'message.data' => 'required|string|max:1400000',
            'message.attributes.ce-type' => 'required|string|max:255',
            'message.attributes.ce-time' => 'nullable|date',
            'message.attributes.ce-source' => 'nullable|string|max:255',
        ]);
        $decoded = base64_decode($request->input('message.data'), true);
        $payload = $decoded === false ? null : json_decode($decoded, true);
        abort_unless(is_array($payload), 422, 'Invalid event data.');
        $payload = $this->preparePayload($payload, (string) $request->input('message.attributes.ce-source'),
            (string) $request->input('message.attributes.ce-type'));
        $delivery = $request->input('message.messageId');
        $id = (string) Str::uuid();
        DB::transaction(function () use ($request, $payload, $delivery, $id) {
            DB::table('google_chat_events')->insertOrIgnore([
                'id' => $id, 'delivery_id' => $delivery, 'event_type' => $request->input('message.attributes.ce-type'),
                'event_time' => $request->input('message.attributes.ce-time')
                    ? \App\Services\GoogleChat\GoogleChatTime::parse($request->input('message.attributes.ce-time')) : now(),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'status' => 'pending',
                'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        // No successful acknowledgment unless the durable inbox row can be read.
        $event = GoogleChatEvent::where('delivery_id', $delivery)->firstOrFail();
        if ($event->status !== 'processed') {
            ProcessGoogleChatEvent::enqueue($event->id);
        }
        return response('', 204);
    }

    /**
     * Only retain complete message data for a known subscription and mapped
     * lead thread. All other messages use the existing resource-name route.
     * The marker is server generated, never accepted from the incoming JSON.
     */
    private function preparePayload(array $payload, string $source, string $type): array
    {
        unset($payload['_crm_trusted_resource']);
        if (!str_starts_with($type, 'google.workspace.chat.message.v1.')) {
            return $payload;
        }

        $subscription = null;
        if (preg_match('~^//workspaceevents\.googleapis\.com/(subscriptions/[A-Za-z0-9_-]+)$~D', $source, $match)) {
            $subscription = GoogleChatSubscription::query()->where('google_name', $match[1])->first();
        }

        $space = $subscription ? substr($subscription->target_resource, strlen('//chat.googleapis.com/')) : '';
        $trusted = $subscription
            && $subscription->target_resource === '//chat.googleapis.com/'.$space
            && in_array($space, config('services.google_chat.allowed_spaces', []), true);

        $keep = function ($resource) use ($trusted, $space) {
            if (!is_array($resource)) {
                return [];
            }
            $name = $resource['name'] ?? null;
            $thread = data_get($resource, 'thread.name');
            if (!$trusted || !is_string($name) || !str_starts_with($name, $space.'/messages/')
                || !is_string($thread) || !str_starts_with($thread, $space.'/threads/')
                || !LeadChatConversation::query()->where('google_space_name', $space)
                    ->where('google_thread_name', $thread)->exists()) {
                return ['name' => $name];
            }

            // Retain only fields the existing text bridge understands.
            return array_intersect_key($resource, array_flip([
                'name', 'thread', 'space', 'sender', 'text', 'argumentText',
                'createTime', 'lastUpdateTime', 'deleteTime', 'clientAssignedMessageId',
            ]));
        };

        $prepared = [];
        if (array_key_exists('message', $payload)) {
            $prepared['message'] = $keep($payload['message']);
        }
        if (isset($payload['messages']) && is_array($payload['messages'])) {
            $prepared['messages'] = array_map(static function ($item) use ($keep) {
                return $keep(is_array($item) && array_key_exists('message', $item) ? $item['message'] : $item);
            }, $payload['messages']);
        }
        if ($trusted) {
            $prepared['_crm_trusted_resource'] = true;
        }

        return $prepared;
    }
}
