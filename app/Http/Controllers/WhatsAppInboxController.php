<?php

namespace App\Http\Controllers;

use App\Models\UserType;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatCrmOutboundMessageService;
use App\Services\WhatsAppConversationVisibilityService;
use App\Services\WhatsApp\InboundMessageContent;
use App\Services\WhatsAppHistoryRetentionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class WhatsAppInboxController extends Controller
{
    public function index(
        WhatsAppConversationVisibilityService $visibility
    ) {
        $this->ensureInboxUser();

        return view(
            'admin.pages.whatsapp.inbox',
            [
                'agents' => $visibility->agentFilterUsers(
                Auth::user(),
                $this->inboxChannel()
            ),

            'inboxChannel' => $this->inboxChannel(),
            ]
        );
    }

    public function conversations(
        Request $request,
        WhatsAppConversationVisibilityService $visibility
    ) {
        $this->ensureInboxUser();

        $user = Auth::user();
        $query = $visibility->visibleConversationsQuery(
        $user,
        $this->inboxChannel()
       );

        $search = trim((string) $request->query('search'));

        if ($search !== '') {
            $query->whereHas(
                'contact',
                function ($contactQuery) use ($search) {
                    $like = '%' . $search . '%';

                    $contactQuery
                        ->where('name', 'LIKE', $like)
                        ->orWhere(
                            'normalized_phone',
                            'LIKE',
                            $like
                        )
                        ->orWhere(
                            'raw_phone',
                            'LIKE',
                            $like
                        );
                }
            );
        }

        if (
    $this->inboxChannel() === 'operations'
        && $request->filled('agent_id')
    ) {
        return response()->json([
            'success' => false,
            'message' => 'Agent filter is not available for Operations.',
        ], 422);
    }

        if ($request->filled('agent_id')) {
            $allowedAgentIds = $visibility
                ->agentFilterUsers($user)
                ->pluck('id')
                ->all();

            if (
                in_array(
                    $request->query('agent_id'),
                    $allowedAgentIds,
                    true
                )
            ) {
                $query->where(
                    'assigned_user_id',
                    $request->query('agent_id')
                );
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $summary = [
            'unread_chats' => (clone $query)->where('unread_count', '>', 0)->count(),
            'unread_messages' => (int) (clone $query)->sum('unread_count'),
            'on_case' => (clone $query)->whereHas('lead.operationCases', fn($case) => $case->whereNull('completed_at'))->count(),
            'old_unread' => (clone $query)->where('unread_count', '>', 0)->where('last_message_at', '<', now()->subDay())->count(),
        ] + app(\App\Services\WhatsApp\WhatsAppResponseTimeService::class)
            ->summary(
            $visibility->visibleConversationsQuery(
                $user,
                $this->inboxChannel()
            ),
            (string) $user->id . ':' . $this->inboxChannel()
        );
        if ($request->query('status') === 'unread') $query->where('unread_count', '>', 0);
        if ($request->query('status') === 'read') $query->where('unread_count', 0);
        if ($request->query('status') === 'on_case') $query->whereHas('lead.operationCases', fn($case) => $case->whereNull('completed_at'));

        $limit = min(
            100,
            max(1, (int) $request->query('limit', 50))
        );

        $offset = max(
            0,
            (int) $request->query('offset', 0)
        );

        $total = (clone $query)->count();

        $conversations = $query
            ->with([
                'contact',
                'assignedUser',
                'lead' => function ($leadQuery) {
                    $leadQuery->withCount('leadFollowups');
                    $leadQuery->withCount(['operationCases as open_cases_count' => fn($case) => $case->whereNull('completed_at')]);
                },
            ])
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $nextOffset = $offset + $conversations->count();

        return response()->json([
            'summary' => $summary,
            'data' =>
                $conversations->map(function ($conversation) {
                    return $this->conversationPayload(
                        $conversation
                    );
                })->values(),
            'meta' => [
                'limit' => $limit,
                'offset' => $offset,
                'next_offset' =>
                    $nextOffset < $total
                        ? $nextOffset
                        : null,
                'has_more' => $nextOffset < $total,
                'total' => $total,
            ],
        ]);
    }

    public function messages(
        Request $request,
        string $conversation,
        WhatsAppConversationVisibilityService $visibility
    ) {
        $this->ensureInboxUser();

        abort_unless(
           $visibility->canAccessConversation(
            Auth::user(),
            $conversation,
            $this->inboxChannel()
          ),
            403
        );

        $validated = $request->validate(['before_id' => ['nullable', 'uuid']]);
        $messageLimit = 50;

        $conversationModel = WhatsAppConversation::query()
            ->with([
                'contact',
                'assignedUser',
                'lead' => function ($leadQuery) {
                    $leadQuery->withCount('leadFollowups');
                    $leadQuery->withCount(['operationCases as open_cases_count' => fn($case) => $case->whereNull('completed_at')]);
                },
            ])
            ->findOrFail($conversation);

        $retention = app(WhatsAppHistoryRetentionService::class);
        $cutoff = $retention->cutoff();
        $query = $retention->retained($conversationModel->messages(), $cutoff)->with('sender');
        if (!empty($validated['before_id'])) {
            $anchor = (clone $query)->whereKey($validated['before_id'])->firstOrFail();
            $query->whereRaw('(COALESCE(message_at, created_at), created_at, id) < (?, ?, ?)', [
                $anchor->getRawOriginal('message_at') ?: $anchor->getRawOriginal('created_at'),
                $anchor->getRawOriginal('created_at'),
                $anchor->id,
            ]);
        }
        $page = $query->orderByRaw('COALESCE(message_at, created_at) DESC')
            ->orderByDesc('created_at')->orderByDesc('id')->limit($messageLimit + 1)->get();
        $hasMore = $page->count() > $messageLimit;
        $messages = $page->take($messageLimit)->reverse()->values();

        $customerWindow = app(
        \App\Services\WhatsApp\CustomerServiceWindow::class
    )->status($conversationModel);

        return response()->json([
            'customer_window' => $customerWindow,
            'conversation' =>
                $this->conversationPayload(
                    $conversationModel
                ),
            'read_cleared' => false,
            'meta' => [
                'limit' => $messageLimit,
                'has_more' => $hasMore,
                'next_before_id' => $hasMore ? optional($messages->first())->id : null,
                'retention_cutoff' => $cutoff->copy()->utc()->format('Y-m-d H:i:s.u'),
            ],
            'messages' =>
                $messages
                    ->map(function ($message) use (
                        $conversationModel
                    ) {
                        $content = $this->inboundContent($message);

                        return [
                            'id' => $message->id,
                            'sort_key' => ($message->message_at ?: $message->created_at)->copy()->utc()->format('Y-m-d H:i:s.u')
                                . '|' . $message->created_at->copy()->utc()->format('Y-m-d H:i:s.u') . '|' . $message->id,
                            'direction' => $message->direction,
                            'sender_type' => $message->sender_type,
                            'sender_name' =>
                                $message->direction === 'incoming'
                                    ? (
                                        optional(
                                            $conversationModel->contact
                                        )->name
                                        ?: 'Customer'
                                    )
                                    : (
                                        optional(
                                            $message->sender
                                        )->name
                                        ?: optional(
                                            $conversationModel
                                                ->assignedUser
                                        )->name
                                        ?: 'Agent'
                                    ),
                            'body' => $content ? InboundMessageContent::display($message) : $message->body,
                            'message_type' => $content['type'] ?? $message->message_type,
                            'media_file_name' => $content['file_name'] ?? $message->media_file_name,
                            // Loaded from WhatCRM through media(); Sales only.
                            'inline_media' => $content !== null && InboundMessageContent::fetchableUrl($content['url']) !== null,
                            'media_url' =>
                            $message->google_drive_file_id
                            || ($content && InboundMessageContent::fetchableUrl($content['url']) !== null)
                                ? route(
                                    $this->inboxChannel() === 'operations'
                                        ? 'admin.operations-whatsapp.media.show'
                                        : 'admin.whatsapp.media.show',
                                    $message->id
                                )
                                : null,
                            'media_mime_type' =>
                                $message->media_mime_type,
                            'provider_status' =>
                                $message->provider_status,
                            'message_at' =>
                                optional($message->message_at)
                                    ->format('d M Y, h:i A'),
                        ];
                    })
                    ->values(),
        ]);
    }

    public function read(
        string $conversation,
        WhatsAppConversationVisibilityService $visibility
    ) {
        $this->ensureInboxUser();

        abort_unless(
            $visibility->canAccessConversation(
            Auth::user(),
            $conversation,
            $this->inboxChannel()
        ),
            403
        );

        return response()->json([
            'success' => true,
            'read_cleared' =>
                $visibility->markReadForUser(
                    Auth::user(),
                    $conversation,
                    $this->inboxChannel()
                ),
        ]);
    }

    public function send(
        Request $request,
        string $conversation,
        WhatsAppConversationVisibilityService $visibility,
        WhatCrmOutboundMessageService $outbound
    ) {
        $this->ensureInboxUser();
        $isOperations = $this->inboxChannel() === 'operations';

        abort_unless(
            $visibility->canAccessConversation(
            Auth::user(),
            $conversation,
            $this->inboxChannel()
        ),
            403
        );

        $validated = $request->validate([
            ...($isOperations ? ['request_id' => ['required', 'uuid']] : []),
            'message_type' => [
                'nullable',
                Rule::in([
                    'text',
                    'image',
                    'video',
                    'audio',
                    'contact',
                    'contacts',
                    'location',
                ]),
            ],
            'message' => [
                'nullable',
                'string',
                'max:4096',
            ],
            'body' => [
                'nullable',
                'string',
                'max:4096',
            ],
            'caption' => [
                'nullable',
                'string',
                'max:4096',
            ],
            'media_url' => [
                'nullable',
                'url',
                'max:2000',
            ],
            'link' => [
                'nullable',
                'url',
                'max:2000',
            ],
            'contacts' => [
                'nullable',
            ],
            'contact' => [
                'nullable',
            ],
            'latitude' => [
                'nullable',
                'numeric',
            ],
            'longitude' => [
                'nullable',
                'numeric',
            ],
            'name' => [
                'nullable',
                'string',
                'max:255',
            ],
            'address' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ]);

        $conversationModel = WhatsAppConversation::query()
            ->with([
                'contact',
                'assignedUser',
            ])
            ->findOrFail($conversation);

            $window = app(
                \App\Services\WhatsApp\CustomerServiceWindow::class
            )->status($conversationModel);

            if (!$isOperations && !$window['open']) {
                return response()->json([
                    'success' => false,
                    'code' => 'CUSTOMER_WINDOW_CLOSED',
                    'message' => '24-hour customer service window is closed. Ask the customer to message again or use an approved WhatsApp template through the existing template workflow.',
                    'customer_window' => $window,
                ], 422);
            }

        try {
            $requestId = $validated['request_id'] ?? null;
            unset($validated['request_id']);
            $send = fn () => $outbound->sendMessage(
                array_merge(
                    $validated,
                    [
                        'number' => $isOperations
                            ? app(\App\Services\WhatsApp\OperationsConversationAddress::class)->recipient($conversationModel)
                            : (optional(
                                $conversationModel->contact
                            )->normalized_phone
                            ?: optional(
                                $conversationModel->contact
                            )->raw_phone),
                        'name' =>
                            optional(
                                $conversationModel->contact
                            )->name,
                        'chat_id' =>
                            $conversationModel->whatcrm_chat_id,
                        'agent_user_id' => Auth::id(),
                        'assigned_agent_user_id' =>
                            $conversationModel->assigned_user_id
                            ?: Auth::id(),
                            'conversation_id' => $conversationModel->id,
                    ]
                ),
                $this->inboxChannel()
            );

            if ($isOperations) {
                $result = app(\App\Services\WhatsApp\OperationsReplyAttempts::class)->send(
                    $requestId, $conversationModel->id, Auth::id(), $validated, $send
                );

                return response()->json($result, $result['http_status']);
            }

            $result = $send();
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        } catch (\Throwable $exception) {
            Log::error(
                'CRM inbox WhatCRM send failed',
                [
                    'conversation_id' => $conversation,
                    'exception_type' => get_class($exception),
                ]
            );

            return response()->json([
                'success' => false,
                'message' => 'CRM could not send the WhatsApp message.',
            ], 500);
        }

        return response()->json($result);
    }

    public function media(
        string $message,
        WhatsAppConversationVisibilityService $visibility
    ) {
        $this->ensureInboxUser();

        $messageModel = WhatsAppMessage::query()
            ->with('conversation')
            ->findOrFail($message);

            abort_unless(
                $messageModel->conversation
                && $visibility->canAccessConversation(
                    Auth::user(),
                    $messageModel->conversation_id,
                    $this->inboxChannel()
                ),
                403
            );

        $content = $this->inboundContent($messageModel);
        abort_unless($messageModel->google_drive_file_id || $content, 404);
        abort_unless(app(WhatsAppHistoryRetentionService::class)
            ->retained(WhatsAppMessage::query())->whereKey($messageModel->id)->exists(), 404);

        if (!$messageModel->google_drive_file_id) {
            $file = app(\App\Services\WhatsApp\InboundMediaFetcher::class)->fetch($content['url'], $content['type']);
            abort_if($file === null, 404);

            return response($file['body'], 200, [
                'Content-Type' => $file['mime_type'],
                'Content-Disposition' => $file['mime_type'] === 'application/pdf' ? 'attachment; filename="document.pdf"' : 'inline',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
                'Cache-Control' => 'private, max-age=300',
            ]);
        }

        try {
            $file = app(\App\Services\Review\GoogleDriveReviewMediaService::class)
                ->download($messageModel->google_drive_file_id);
        } catch (\Throwable $e) {
            Log::error('Review WhatsApp media proxy failed', [
                'message_id' => $messageModel->id,
                'error' => $e->getMessage(),
            ]);

            abort(404);
        }

        return response($file['body'], 200)
            ->header(
                'Content-Type',
                $messageModel->media_mime_type
                    ?: $file['mime_type']
                    ?: 'application/octet-stream'
            )
            ->header('Cache-Control', 'private, max-age=300');
    }

    /** Parsed content of an incoming Sales message; null for all other messages. */
    private function inboundContent(WhatsAppMessage $message): ?array
    {
        return $message->direction === 'incoming' && $this->inboxChannel() === 'sales'
            ? InboundMessageContent::of($message)
            : null;
    }

    private function conversationPayload(
        WhatsAppConversation $conversation
    ): array {
        $lead = null;

        if ($conversation->lead_id) {
            $lead = $conversation->relationLoaded('lead')
                ? $conversation->lead
                : $conversation
                    ->lead()
                    ->withCount('leadFollowups')
                    ->first();
        }

        $followupsCount = $lead
            ? (int) ($lead->lead_followups_count ?? 0)
            : 0;

        $previewAt = $conversation->last_message_at;
        $previewRetained = $previewAt && $previewAt->gte(app(WhatsAppHistoryRetentionService::class)->cutoff());

        return [
            'id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'lead_id' => $conversation->lead_id,
            'lead_view_url' => $lead ? route('admin.leads.view', $lead->id) : null,
            'on_case' => $lead ? (int) ($lead->open_cases_count ?? 0) > 0 : false,
            'lead_followup_url' =>
                $lead
                    ? route(
                        'admin.leads.follow-up.create',
                        $lead->id
                    )
                    : null,
            'followups_count' => $followupsCount,
            'contact_name' =>
                optional($conversation->contact)->name
                ?: 'Unknown',
            'number' =>
                optional($conversation->contact)
                    ->normalized_phone
                ?: optional($conversation->contact)->raw_phone,
            'raw_phone' =>
                optional($conversation->contact)->raw_phone,
            'assigned_user_id' =>
                $conversation->assigned_user_id,
            'assigned_user_name' =>
                optional($conversation->assignedUser)->name,
            'last_message' => $previewRetained ? $conversation->last_message : null,
            'last_message_at' =>
                optional($previewRetained ? $previewAt : null)
                    ->format('d M Y, h:i A'),
            'last_message_human' =>
                optional($previewRetained ? $previewAt : null)
                    ->diffForHumans(),
            'unread_count' => (int) $conversation->unread_count,
            'status' => $conversation->status,
        ];
    }

        private function ensureInboxUser(): void
        {
            $role = optional(Auth::user()->userType)->user_type;

            $isPrivileged =
                $role === UserType::SUPER_ADMIN
                || $role === UserType::OWNER
                || in_array($role, UserType::ADMIN_ROLES, true);

            $isSales = in_array(
                $role,
                UserType::SALES_ROLES,
                true
            );

            $isOperations = in_array(
                $role,
                UserType::OPERATIONS_ROLES,
                true
            );

            $allowed = $this->inboxChannel() === 'operations'
                ? ($isPrivileged || $isOperations)
                : ($isPrivileged || $isSales);

            abort_unless($allowed, 403);
        }

      private function inboxChannel(): string
        {
            return request()->routeIs('admin.operations-whatsapp.*')
                ? 'operations'
                : 'sales';
        }
}
