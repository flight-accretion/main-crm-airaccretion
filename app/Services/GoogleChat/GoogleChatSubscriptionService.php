<?php

namespace App\Services\GoogleChat;

use App\Models\GoogleChatSubscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleChatSubscriptionService
{
    public function __construct(
        private GoogleChatClient $client
    ) {
    }


    public function ensure(): GoogleChatSubscription
    {
        return $this->ensureForSpace($this->client->spaceName());
    }

    public function ensureForSpace(string $spaceName): GoogleChatSubscription
    {
        if (!in_array($spaceName, config('services.google_chat.allowed_spaces', []), true)) {
            throw new RuntimeException('Google Space is not approved.');
        }
        return \Illuminate\Support\Facades\Cache::lock('google-chat:subscription:'.sha1($spaceName), 180)
            ->block(5, fn () => $this->ensureRecord($spaceName));
    }

    private function ensureRecord(string $spaceName): GoogleChatSubscription
    {
        $record =
            GoogleChatSubscription::query()
                ->where('target_resource', '//chat.googleapis.com/'.$spaceName)
                ->first();


        if (
            !$record
        ) {

            $record =
                GoogleChatSubscription::create([
                    'target_resource' => '//chat.googleapis.com/'.$spaceName,

                    'status' =>
                        'pending',
                ]);
        }


        try {
            if ($record->google_name) {
                // The local expiry is not proof that Google is still delivering events.
                $response = Http::timeout(30)
                    ->withToken($this->client->accessToken())
                    ->acceptJson()
                    ->get('https://workspaceevents.googleapis.com/v1/'.$record->google_name);

                if ($response->status() === 404) {
                    // Google removed the expired subscription. Recreate only on a
                    // confirmed missing resource, never on an auth/network error.
                    $record->update(['google_name' => null, 'expire_time' => null]);
                } else {
                    if (!$response->successful()) {
                        throw new RuntimeException('Workspace Events lookup failed. HTTP '.$response->status());
                    }

                    $remote = $response->json();
                    if (!is_array($remote)
                        || ($remote['name'] ?? null) !== $record->google_name
                        || ($remote['targetResource'] ?? null) !== $record->target_resource) {
                        throw new RuntimeException('Workspace Events returned an unexpected subscription.');
                    }

                    $state = $remote['state'] ?? null;
                    if ($state === 'DELETED') {
                        $record->update(['google_name' => null, 'expire_time' => null]);
                    } elseif ($state !== 'ACTIVE') {
                        // An administrator must repair the reported suspension cause
                        // before reactivation. Do not create a competing subscription.
                        $reason = $remote['suspensionReason'] ?? 'UNKNOWN';
                        $reason = is_string($reason) && preg_match('/^[A-Z_]+$/D', $reason)
                            ? $reason : 'UNKNOWN';
                        throw new RuntimeException('Workspace Events subscription not active: '.$reason);
                    } else {
                        if (empty($remote['expireTime'])) {
                            throw new RuntimeException('Workspace Events subscription expiry missing.');
                        }

                        $expiry = GoogleChatTime::parse($remote['expireTime']);
                        // Full-resource subscriptions have a shorter renewal window,
                        // whose lifetime is much shorter than name-only delivery.
                        $renewBefore = data_get($remote, 'payloadOptions.includeResource', false)
                            ? now()->addHours(2)
                            : now()->addDays(2);

                        $record->update([
                            'expire_time' => $expiry,
                            'status' => 'active',
                            'last_error' => null,
                        ]);

                        if ($expiry->gt($renewBefore)) {
                            return $record->fresh();
                        }

                        return $this->renew($record);
                    }
                }
            }

            return $this->create($record);
        } catch (\Throwable $e) {
            $record->update([
                'status' => 'error',
                'last_error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }


    private function create(
        GoogleChatSubscription $record
    ): GoogleChatSubscription {

        $topic =
            trim(
                (string)
                config(
                    'services.google_chat.pubsub_topic'
                )
            );


        if (
            $topic === ''
        ) {

            throw new RuntimeException(
                'GOOGLE_CHAT_PUBSUB_TOPIC is missing.'
            );
        }


        $response =
            Http::timeout(30)

                ->withToken(
                    $this->client
                        ->accessToken()
                )

                ->acceptJson()

                ->post(

                    'https://workspaceevents.googleapis.com/v1/subscriptions',

                    [

                        'targetResource' =>
                            $record->target_resource,

                        'eventTypes' => [

                            'google.workspace.chat.message.v1.created',

                            'google.workspace.chat.message.v1.updated',

                            'google.workspace.chat.message.v1.deleted',
                        ],

                        'notificationEndpoint' => [

                            'pubsubTopic' =>
                                $topic,
                        ],

                        /*
                         * Full resource avoids a separate message GET when complete.
                         * The hourly check renews shorter subscriptions early.
                         * Existing subscriptions retain their current payload mode.
                         */

                        'payloadOptions' => [

                            'includeResource' =>
                                true,
                        ],

                        /*
                         * 0 = maximum possible lifetime.
                         */

                        'ttl' =>
                            '0s',
                    ]
                );


        if (
            !$response->successful()
        ) {

            throw new RuntimeException(

                'Workspace Events create failed. HTTP '

                .

                $response->status()

                .

                ': '

                .

                $response->body()
            );
        }


        return
            $this->persist(

                $record,

                $this->waitForOperation(
                    $response->json()
                )
            );
    }


    private function renew(
        GoogleChatSubscription $record
    ): GoogleChatSubscription {

        $response =
            Http::timeout(30)

                ->withToken(
                    $this->client
                        ->accessToken()
                )

                ->acceptJson()

                ->patch(

                    'https://workspaceevents.googleapis.com/v1/'
                    .
                    $record->google_name
                    .
                    '?updateMask=ttl',

                    [

                        'name' =>
                            $record
                                ->google_name,

                        'ttl' =>
                            '0s',
                    ]
                );


        if (
            !$response->successful()
        ) {

            throw new RuntimeException(

                'Workspace Events renewal failed. HTTP '

                .

                $response->status()

                .

                ': '

                .

                $response->body()
            );
        }


        return
            $this->persist(

                $record,

                $this->waitForOperation(
                    $response->json()
                )
            );
    }


    private function waitForOperation(
        array $operation
    ): array {

        for (
            $attempt = 0;

            $attempt < 20;

            $attempt++
        ) {

            if (
                !empty(
                    $operation['done']
                )
            ) {

                if (
                    !empty(
                        $operation['error']
                    )
                ) {

                    throw new RuntimeException(
                        json_encode(
                            $operation['error']
                        )
                    );
                }


                return
                    $operation['response']
                    ??
                    throw new RuntimeException(
                        'No subscription returned by Google.'
                    );
            }


            $name =
                $operation['name']
                ??
                null;


            if (
                !$name
            ) {

                throw new RuntimeException(
                    'Workspace operation name missing.'
                );
            }


            sleep(1);


            $response =
                Http::timeout(20)

                    ->withToken(
                        $this->client
                            ->accessToken()
                    )

                    ->acceptJson()

                    ->get(
                        'https://workspaceevents.googleapis.com/v1/'
                        .
                        $name
                    );


            if (
                !$response->successful()
            ) {

                throw new RuntimeException(
                    'Workspace operation lookup failed.'
                );
            }


            $operation =
                $response->json();
        }


        throw new RuntimeException(
            'Workspace Events operation timed out.'
        );
    }


    private function persist(
        GoogleChatSubscription $record,
        array $subscription
    ): GoogleChatSubscription {

        if (isset($subscription['state']) && $subscription['state'] !== 'ACTIVE') {
            throw new RuntimeException('Google did not return an active subscription.');
        }
        if (empty($subscription['expireTime'])) {
            throw new RuntimeException('Workspace Events subscription expiry missing.');
        }

        $record->update([

            'google_name' =>
                $subscription['name']
                ??
                $record->google_name,

            'target_resource' =>
                $subscription[
                    'targetResource'
                ]
                ??
                $record
                    ->target_resource,

            'expire_time' =>
                !empty(
                    $subscription[
                        'expireTime'
                    ]
                )
                    ? GoogleChatTime::parse(
                        $subscription[
                            'expireTime'
                        ]
                    )
                    : null,

            'last_renewed_at' =>
                now(),

            'status' =>
                'active',

            'last_error' =>
                null,
        ]);


        return
            $record->fresh();
    }
}
