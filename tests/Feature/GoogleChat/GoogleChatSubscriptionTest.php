<?php

namespace Tests\Feature\GoogleChat;

use App\Models\GoogleChatSubscription;
use App\Services\GoogleChat\{GoogleChatClient, GoogleChatSubscriptionService};
use Illuminate\Support\Facades\Http;

class GoogleChatSubscriptionTest extends GoogleChatTestCase
{
    public function test_subscription_is_scoped_and_reused_per_space(): void
    {
        $this->harden();
        config(['services.google_chat.allowed_spaces' => ['spaces/one', 'spaces/two'],
            'services.google_chat.pubsub_topic' => 'projects/test/topics/chat']);
        $client = $this->mock(GoogleChatClient::class);
        $client->shouldReceive('accessToken')->andReturn('test');
        Http::fake(function ($request) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'name' => 'subscriptions/one', 'targetResource' => '//chat.googleapis.com/spaces/one',
                    'state' => 'ACTIVE', 'expireTime' => now()->addDays(7)->toIso8601String(),
                    'payloadOptions' => ['includeResource' => false],
                ]);
            }
            $target = $request['targetResource'];
            return Http::response(['done' => true, 'response' => [
                'name' => 'subscriptions/'.basename($target), 'targetResource' => $target,
                'expireTime' => now()->addDays(7)->toIso8601String(),
            ]]);
        });
        $service = app(GoogleChatSubscriptionService::class);
        $one = $service->ensureForSpace('spaces/one');
        $two = $service->ensureForSpace('spaces/two');
        $this->assertNotSame($one->id, $two->id);
        $this->assertSame($one->id, $service->ensureForSpace('spaces/one')->id);
        $this->assertSame(2, GoogleChatSubscription::count());
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['payloadOptions']['includeResource'] === true);
    }

    public function test_locally_unexpired_suspended_subscription_is_not_reported_active(): void
    {
        $this->harden();
        config(['services.google_chat.allowed_spaces' => ['spaces/one']]);
        $record = GoogleChatSubscription::create([
            'target_resource' => '//chat.googleapis.com/spaces/one', 'google_name' => 'subscriptions/one',
            'status' => 'active', 'expire_time' => now()->addDays(6),
        ]);
        $this->mock(GoogleChatClient::class)->shouldReceive('accessToken')->andReturn('test');
        Http::fake(['*' => Http::response([
            'name' => 'subscriptions/one', 'targetResource' => $record->target_resource,
            'state' => 'SUSPENDED', 'suspensionReason' => 'ENDPOINT_PERMISSION_DENIED',
        ])]);

        try {
            app(GoogleChatSubscriptionService::class)->ensureForSpace('spaces/one');
            $this->fail('Suspension must surface as an error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ENDPOINT_PERMISSION_DENIED', $e->getMessage());
        }

        $this->assertSame('error', $record->fresh()->status);
        $this->assertSame('subscriptions/one', $record->fresh()->google_name);
        Http::assertSentCount(1);
    }

    public function test_full_resource_subscription_is_renewed_before_its_short_expiry(): void
    {
        $this->harden();
        config(['services.google_chat.allowed_spaces' => ['spaces/one']]);
        $record = GoogleChatSubscription::create([
            'target_resource' => '//chat.googleapis.com/spaces/one', 'google_name' => 'subscriptions/one',
            'status' => 'active', 'expire_time' => now()->addMinutes(90),
        ]);
        $this->mock(GoogleChatClient::class)->shouldReceive('accessToken')->andReturn('test');
        Http::fake(function ($request) use ($record) {
            $remote = [
                'name' => 'subscriptions/one', 'targetResource' => $record->target_resource,
                'state' => 'ACTIVE', 'payloadOptions' => ['includeResource' => true],
                'expireTime' => now()->addMinutes(90)->toIso8601String(),
            ];
            if ($request->method() === 'GET') {
                return Http::response($remote);
            }
            $this->assertSame('PATCH', $request->method());
            $remote['expireTime'] = now()->addHours(4)->toIso8601String();
            return Http::response(['done' => true, 'response' => $remote]);
        });

        $renewed = app(GoogleChatSubscriptionService::class)->ensureForSpace('spaces/one');
        $this->assertTrue($renewed->expire_time->gt(now()->addHours(3)));
        Http::assertSentCount(2);
    }
}
