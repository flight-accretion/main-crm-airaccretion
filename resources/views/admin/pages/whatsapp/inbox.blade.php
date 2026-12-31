@extends('admin.layouts.header')

@section('content')
    <style>
        body {
            overflow: hidden;
        }

        .wa-inbox-page {
            height: calc(100vh - 60px);
            height: calc(100dvh - 60px);
            min-height: 0;
            overflow: hidden;
        }

        .wa-inbox-shell {
            display: grid;
            grid-template-columns: minmax(300px, 390px) minmax(0, 1fr);
            height: 100%;
            min-height: 0;
            overflow: hidden;
            border: 1px solid rgb(226 232 240);
            background: #fff;
        }

        .wa-list-pane {
            order: 1;
            border-right: 1px solid rgb(226 232 240);
            min-width: 0;
            min-height: 0;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }

        .wa-chat-pane {
            order: 2;
            min-width: 0;
            min-height: 0;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            background: #f8fafc;
        }

        .wa-toolbar {
            padding: 14px;
            border-bottom: 1px solid rgb(226 232 240);
            display: grid;
            gap: 10px;
            background: #fff;
            flex: 0 0 auto;
        }

        .wa-filter-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .wa-conversation-list {
            flex: 1 1 auto;
            overflow-y: auto;
            overflow-x: hidden;
            min-height: 0;
        }

        .wa-show-more-wrap {
            padding: 12px 14px;
            background: #fff;
        }

        .wa-show-more {
            width: 100%;
            justify-content: center;
        }

        .wa-contact-row {
            width: 100%;
            border: 0;
            border-bottom: 1px solid rgb(241 245 249);
            background: #fff;
            padding: 12px 14px;
            text-align: left;
            display: grid;
            gap: 5px;
            cursor: pointer;
        }

        .wa-contact-row:hover,
        .wa-contact-row.is-active {
            background: #ecfdf5;
        }

        .wa-contact-row:focus-visible {
            outline: 2px solid #2563eb;
            outline-offset: -2px;
        }

        .wa-contact-top {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto auto;
            gap: 8px;
            align-items: center;
        }

        .wa-contact-name-line {
            min-width: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .wa-contact-bottom {
            min-width: 0;
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: center;
            gap: 8px;
        }

        .wa-contact-name,
        .wa-contact-number,
        .wa-contact-message {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .wa-contact-name {
            font-weight: 600;
            color: #0f172a;
        }

        .wa-contact-number {
            color: #64748b;
            font-size: 12px;
        }

        .wa-contact-message {
            color: #475569;
            font-size: 13px;
            min-width: 0;
            flex: 1 1 auto;
        }

        .wa-unread-pill {
            min-width: 24px;
            height: 24px;
            border-radius: 999px;
            padding: 0 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            background: #16a34a;
            font-size: 12px;
            font-weight: 700;
        }

        .wa-followup-pill {
            min-width: 22px;
            height: 22px;
            border-radius: 999px;
            padding: 0 7px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #1d4ed8;
            background: #dbeafe;
            font-size: 11px;
            font-weight: 700;
            flex: 0 0 auto;
            margin-right: 5px;
        }

        .wa-view-lead {
            flex: 0 0 auto;
            padding: 4px 8px;
            font-size: 11px;
            line-height: 1.2;
            white-space: nowrap;
            width: auto !important;
        }

        .wa-chat-header {
            min-height: 74px;
            padding: 14px 18px;
            border-bottom: 1px solid rgb(226 232 240);
            background: #fff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex: 0 0 auto;
        }

        .wa-chat-title {
            min-width: 0;
        }

        .wa-chat-title h4 {
            margin: 0;
            font-size: 17px;
            font-weight: 700;
            color: #0f172a;
        }

        .wa-chat-title p {
            margin: 3px 0 0;
            color: #64748b;
            font-size: 13px;
        }

        .wa-messages {
            flex: 1;
            min-height: 0;
            overflow: auto;
            padding: 18px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .wa-message-row {
            display: flex;
        }

        .wa-message-row.is-outgoing {
            justify-content: flex-end;
        }

        .wa-bubble {
            max-width: min(72%, 680px);
            border: 1px solid rgb(226 232 240);
            background: #fff;
            color: #0f172a;
            padding: 10px 12px;
            border-radius: 8px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        }

        .wa-message-row.is-outgoing .wa-bubble {
            background: #dcfce7;
            border-color: #bbf7d0;
        }

        .wa-bubble-body {
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            line-height: 1.45;
        }

        .wa-bubble-meta {
            margin-top: 7px;
            font-size: 11px;
            color: #64748b;
            display: flex;
            gap: 8px;
            justify-content: flex-end;
        }

        .wa-empty-state {
            padding: 28px 18px;
            color: #64748b;
            text-align: center;
        }

        .wa-composer {
            border-top: 1px solid rgb(226 232 240);
            background: #fff;
            padding: 12px 14px;
            display: grid;
            gap: 10px;
            flex: 0 0 auto;
        }

        .wa-composer-grid {
            display: grid;
            grid-template-columns: 150px minmax(0, 1fr) auto;
            gap: 10px;
            align-items: stretch;
        }

        .wa-composer textarea {
            min-height: 46px;
            max-height: 120px;
            resize: none;
        }

        .wa-extra-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .wa-extra-fields.is-hidden,
        .wa-contact-fields.is-hidden,
        .wa-location-fields.is-hidden {
            display: none;
        }

        .wa-contact-fields,
        .wa-location-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .wa-send-status {
            min-height: 18px;
            color: #64748b;
            font-size: 12px;
        }

        .wa-send-status.is-error {
            color: #dc2626;
        }

        .wa-send-status.is-success {
            color: #16a34a;
        }

        @media (max-width: 991px) {
            .wa-inbox-shell {
                grid-template-columns: 1fr;
                grid-template-rows: minmax(180px, 34%) minmax(0, 1fr);
            }

            .wa-list-pane {
                border-right: 0;
                border-bottom: 1px solid rgb(226 232 240);
                max-height: none;
            }

            .wa-chat-pane {
                min-height: 0;
            }

            .wa-composer-grid,
            .wa-extra-fields,
            .wa-contact-fields,
            .wa-location-fields {
                grid-template-columns: 1fr;
            }
        }

        /* Sales / Operations WhatsApp channel switch */

        .wa-page-heading-switch {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }

        .wa-page-heading-switch .wa-page-title {
            margin: 0;
        }

        .wa-channel-switch {
            display: inline-flex;
            gap: 5px;
            padding: 5px;
            background: #e9eef5;
            border: 1px solid #dbe3ee;
            border-radius: 10px;
        }

        .wa-channel-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 16px;
            text-decoration: none;
            color: #475569;
            font-size: 13px;
            font-weight: 600;
            border-radius: 7px;
            transition: background .15s ease;
            white-space: nowrap;
        }

        .wa-channel-link:hover {
            background: #ffffff;
            color: #0f172a;
        }

        .wa-channel-link.is-active {
            background: #ffffff;
            color: #075e54;
            box-shadow: 0 1px 5px rgba(0,0,0,.08);
        }

        .wa-channel-link:focus-visible {
            outline: 2px solid #2563eb;
            outline-offset: 2px;
        }

        @media (max-width: 767px) {
            .wa-channel-switch {
                width: 100%;
            }

            .wa-channel-link {
                flex: 1;
                padding: 9px 10px;
                font-size: 12px;
            }
        }
    </style>

    <link rel="stylesheet" href="{{ asset('assets/admin/css/crm/whatsapp-inbox.css') }}">
   
   <div class="wa-inbox-page">

    @php
        $currentWaChannel = ($inboxChannel ?? 'sales');

        $waUserRole = optional(
            auth()->user()->userType
        )->user_type;

        $canSwitchWhatsApp = in_array(
            $waUserRole,
            [
                \App\Models\UserType::SUPER_ADMIN,
                \App\Models\UserType::OWNER,
            ],
            true
        );
    @endphp

    <div class="wa-page-heading-switch">
        <h1 class="wa-page-title">
            {{ $currentWaChannel === 'operations'
                ? 'Operations WhatsApp Inbox'
                : 'Sales WhatsApp Inbox' }}
        </h1>

        @if($canSwitchWhatsApp)
            <div class="wa-channel-switch">
                <a
                    href="{{ route('admin.whatsapp.index') }}"
                    class="wa-channel-link {{ $currentWaChannel === 'sales' ? 'is-active' : '' }}"
                >
                    <i class="ri-whatsapp-line"></i>
                    Sales WhatsApp
                </a>

                <a
                    href="{{ route('admin.operations-whatsapp.index') }}"
                    class="wa-channel-link {{ $currentWaChannel === 'operations' ? 'is-active' : '' }}"
                >
                    <i class="ri-customer-service-2-line"></i>
                    Operations WhatsApp
                </a>
            </div>
        @endif
    </div>
        <section class="wa-summary" aria-label="Inbox summary">
            <div><strong id="wa-summary-unread">--</strong><span>Unread chats</span><small id="wa-summary-old">&mdash;</small></div>
            <div><strong id="wa-summary-messages">--</strong><span>Unread messages</span><small>Customer messages not read</small></div>
            <div><strong id="wa-summary-cases">--</strong><span>Chats with open cases</span><small>Linked Operations cases</small></div>
            <div>
                <!-- <strong id="wa-summary-response">--</strong> -->
            <!-- <span>Avg first response</span>
            <small id="wa-summary-response-note">Last 7 days</small> -->
        </div>
        </section>
        <div class="wa-inbox-shell">
        <section class="wa-chat-pane">
            <div class="wa-chat-header">
                <div class="wa-chat-title">
                    <h4 id="wa-chat-name">
                        Select a conversation
                    </h4>
                    <p id="wa-chat-meta">
                        -
                    </p>
                </div>

                <div class="wa-header-actions"><a id="wa-open-lead" class="ti-btn ti-btn-light" target="_blank" rel="noopener noreferrer" hidden>Open lead <i class="ri-external-link-line" aria-hidden="true"></i></a><span
                    class="badge bg-success/10 text-success"
                    id="wa-chat-agent"
                >
                    -
                </span></div>
            </div>

            <div class="wa-messages" id="wa-messages">
                <div class="wa-empty-state">
                    No conversation selected.
                </div>
            </div>

            <form class="wa-composer" id="wa-send-form">
                <div
                id="wa-window-notice"
                role="status"
                style="
                    display:none;
                    padding:10px 12px;
                    border:1px solid #fcd34d;
                    border-radius:8px;
                    background:#fffbeb;
                    color:#92400e;
                    font-size:13px;
                "
            ></div>
                <div class="wa-composer-grid">
                    <select
                        id="wa-message-type"
                        class="ti-form-select"
                    >
                        <option value="text">Text</option>
                        <option value="image">Image</option>
                        <option value="video">Video</option>
                        <option value="audio">Audio</option>
                        <option value="contact">Contact</option>
                        <option value="location">Location</option>
                    </select>

                    <textarea
                        id="wa-message-body"
                        class="form-control"
                        placeholder="Type a message"
                        rows="1"
                        disabled
                    ></textarea>

                    <button
                        type="submit"
                        id="wa-send-button"
                        class="ti-btn ti-btn-primary"
                        disabled
                    >
                        <i class="ri-send-plane-line" aria-hidden="true"></i> Send
                    </button>
                </div>

                <div
                    class="wa-extra-fields is-hidden"
                    id="wa-media-fields"
                >
                    <input
                        type="url"
                        id="wa-media-url"
                        class="form-control"
                        placeholder="Media URL"
                        disabled
                    >
                    <input
                        type="text"
                        id="wa-media-caption"
                        class="form-control"
                        placeholder="Caption"
                        disabled
                    >
                </div>

                <div
                    class="wa-contact-fields is-hidden"
                    id="wa-contact-fields"
                >
                    <input
                        type="text"
                        id="wa-contact-name"
                        class="form-control"
                        placeholder="Contact name"
                        disabled
                    >
                    <input
                        type="text"
                        id="wa-contact-phone"
                        class="form-control"
                        placeholder="Contact phone"
                        disabled
                    >
                </div>

                <div
                    class="wa-location-fields is-hidden"
                    id="wa-location-fields"
                >
                    <input
                        type="number"
                        step="any"
                        id="wa-location-latitude"
                        class="form-control"
                        placeholder="Latitude"
                        disabled
                    >
                    <input
                        type="number"
                        step="any"
                        id="wa-location-longitude"
                        class="form-control"
                        placeholder="Longitude"
                        disabled
                    >
                    <input
                        type="text"
                        id="wa-location-name"
                        class="form-control"
                        placeholder="Location name"
                        disabled
                    >
                    <input
                        type="text"
                        id="wa-location-address"
                        class="form-control"
                        placeholder="Address"
                        disabled
                    >
                </div>

                <div
                    class="wa-send-status"
                    id="wa-send-status"
                ></div>
            </form>
        </section>

        <aside class="wa-list-pane">
            <div class="wa-toolbar">
                <h2>Chats</h2>
                <input
                    type="search"
                    id="wa-search"
                    class="form-control"
                    placeholder="Search number or name"
                    autocomplete="off"
                >
               
            <div class="wa-filter-grid"
                @if(($inboxChannel ?? 'sales') === 'operations')
                    style="grid-template-columns: 1fr;"
                @endif
            >
                <select id="wa-status-filter" class="ti-form-select">
                    <option value="" selected>All chats</option>
                    <option value="unread">Unread</option>
                    <option value="read">Read</option>

                    @if(($inboxChannel ?? 'sales') === 'operations')
                       <option value="on_case">On case</option>
                    @else
                        <option value="on_case">On case</option>
                    @endif
                </select>

                @if(($inboxChannel ?? 'sales') === 'operations')
                    <select id="wa-agent-filter" hidden>
                        <option value="">All agents</option>
                    </select>
                @else
                    <select id="wa-agent-filter" class="ti-form-select">
                        <option value="">All agents</option>
                        @foreach($agents as $agent)
                            <option value="{{ $agent->id }}">
                                {{ $agent->name }}
                            </option>
                        @endforeach
                    </select>
                @endif
            </div>
                <nav class="wa-status-chips" aria-label="Chat status">
                    <button type="button" data-wa-status="" aria-pressed="true">All</button>
                    <button type="button" data-wa-status="unread" aria-pressed="false">Unread</button>
                    <button type="button" data-wa-status="on_case" aria-pressed="false">On case</button>
                    <button type="button" data-wa-status="read" aria-pressed="false">Read</button>
                </nav>
            </div>

            <div
                class="wa-conversation-list"
                id="wa-conversations"
            >
                <div class="wa-empty-state">
                    Loading conversations...
                </div>
            </div>
        </aside>
        </div>
    </div>

    @php
    $waRoutePrefix = ($inboxChannel ?? 'sales') === 'operations'
        ? 'admin.operations-whatsapp.'
        : 'admin.whatsapp.';
   @endphp

    <script>
        (() => {
            const endpoints = {
            conversations: @json(route($waRoutePrefix . 'conversations')),
            messages: @json(route($waRoutePrefix . 'messages', ['conversation' => '__CONVERSATION__'])),
            send: @json(route($waRoutePrefix . 'send', ['conversation' => '__CONVERSATION__'])),
            read: @json(route($waRoutePrefix . 'read', ['conversation' => '__CONVERSATION__'])),
          };
        const isOperationsInbox =
            @json(($inboxChannel ?? 'sales') === 'operations');
            const csrfToken = @json(csrf_token());
            const pollIntervalMs = 5000;
            const conversationsEl = document.getElementById('wa-conversations');
            const messagesEl = document.getElementById('wa-messages');
            const searchEl = document.getElementById('wa-search');
            const statusEl = document.getElementById('wa-status-filter');
            const agentEl = document.getElementById('wa-agent-filter');
            const chatNameEl = document.getElementById('wa-chat-name');
            const chatMetaEl = document.getElementById('wa-chat-meta');
            const chatAgentEl = document.getElementById('wa-chat-agent');
            const openLeadEl = document.getElementById('wa-open-lead');
            document.querySelectorAll('[data-wa-status]').forEach(button => button.addEventListener('click', () => {
                statusEl.value = button.dataset.waStatus;
                statusEl.dispatchEvent(new Event('change'));
            }));
            statusEl.addEventListener('change', () => document.querySelectorAll('[data-wa-status]').forEach(button => {
                button.setAttribute('aria-pressed', String(button.dataset.waStatus === statusEl.value));
            }));
            const sendFormEl = document.getElementById('wa-send-form');
            const windowNoticeEl =
            document.getElementById('wa-window-notice');

            let currentCustomerWindow = null;

            const updateCustomerWindow = (windowStatus) => {
                currentCustomerWindow = windowStatus || {
                    open: false,
                    expires_at: null,
                    reason: 'no_customer_message',
                };

                const expiresAt = currentCustomerWindow.expires_at
                    ? new Date(currentCustomerWindow.expires_at).getTime()
                    : null;

                const isOpen = Boolean(
                    currentCustomerWindow.open
                    && expiresAt
                    && Number.isFinite(expiresAt)
                    && Date.now() < expiresAt
                );

                setComposerEnabled(Boolean(state.selectedId) && isOpen);

                if (isOpen) {
                    windowNoticeEl.style.display = 'none';
                    windowNoticeEl.textContent = '';
                    return;
                }

                windowNoticeEl.style.display = 'block';
                windowNoticeEl.textContent =
                    '24-hour customer service window closed. Normal replies are unavailable. The customer must send a new message, or an approved template must be sent through the existing workflow.';
            };
            const messageTypeEl = document.getElementById('wa-message-type');
            const messageBodyEl = document.getElementById('wa-message-body');
            const sendButtonEl = document.getElementById('wa-send-button');
            const sendStatusEl = document.getElementById('wa-send-status');
            const mediaFieldsEl = document.getElementById('wa-media-fields');
            const mediaUrlEl = document.getElementById('wa-media-url');
            const mediaCaptionEl = document.getElementById('wa-media-caption');
            const contactFieldsEl = document.getElementById('wa-contact-fields');
            const contactNameEl = document.getElementById('wa-contact-name');
            const contactPhoneEl = document.getElementById('wa-contact-phone');
            const locationFieldsEl = document.getElementById('wa-location-fields');
            const locationLatitudeEl = document.getElementById('wa-location-latitude');
            const locationLongitudeEl = document.getElementById('wa-location-longitude');
            const locationNameEl = document.getElementById('wa-location-name');
            const locationAddressEl = document.getElementById('wa-location-address');

            const state = {
                conversations: [],
                selectedId: null,
                searchTimer: null,
                pollTimer: null,
                isPolling: false,
                pageSize: 50,
                nextOffset: 0,
                hasMore: false,
                total: 0,
                isLoadingMore: false,
                messages: [],
                historyCursor: null,
                hasOlderMessages: false,
                hasLoadedHistory: false,
                isLoadingHistory: false,
                historyError: '',
                messageRequestId: 0,
            };

            const escapeHtml = (value) => String(value ?? '')
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');

            const endpointFor = (template, id) =>
                template.replace('__CONVERSATION__', encodeURIComponent(id));

            const conversationLabel = (conversation) =>
                conversation.contact_name && conversation.contact_name !== 'Unknown'
                    ? conversation.contact_name
                    : (conversation.number || 'Unknown');

            const buildQuery = ({
                limit = state.pageSize,
                offset = 0,
            } = {}) => {
                const params = new URLSearchParams();
                const search = searchEl.value.trim();

                params.set('limit', String(limit));
                params.set('offset', String(offset));

                if (search) {
                    params.set('search', search);
                }

                if (statusEl.value) {
                    params.set('status', statusEl.value);
                }

                if (agentEl.value) {
                    params.set('agent_id', agentEl.value);
                }

                return params.toString();
            };

            const mergeConversations = (incoming, mode = 'replace') => {
                if (mode === 'replace') {
                    state.conversations = incoming;
                    return;
                }

                if (mode === 'append') {
                    const existingIds = new Set(state.conversations.map((conversation) => conversation.id));
                    state.conversations = [
                        ...state.conversations,
                        ...incoming.filter((conversation) => !existingIds.has(conversation.id)),
                    ];
                    return;
                }

                const incomingIds = new Set(incoming.map((conversation) => conversation.id));
                state.conversations = [
                    ...incoming,
                    ...state.conversations.filter((conversation) => !incomingIds.has(conversation.id)),
                ];
            };

            const renderConversations = () => {
                if (!state.conversations.length) {
                    conversationsEl.innerHTML = '<div class="wa-empty-state">No conversations found.</div>';
                    return;
                }

                const rows = state.conversations.map((conversation) => {
                    const activeClass = conversation.id === state.selectedId ? ' is-active' : '';
                    const unread = Number(conversation.unread_count || 0);
                    const followups = isOperationsInbox
                    ? 0
                    : Number(conversation.followups_count || 0);
                    const unreadBadge = unread > 0
                        ? `<span class="wa-unread-pill">${unread}</span>`
                        : '';
                    const followupBadge = followups > 0
                        ? `<span class="wa-followup-pill" title="Follow-ups">${followups}</span>`
                        : '';
                    const viewLeadButton = conversation.on_case ? '<span class="wa-case-tag">Open case</span>' : '';
                    const initials = conversationLabel(conversation).split(/\s+/).filter(Boolean).slice(0, 2).map(word => word[0]).join('').toUpperCase();

                    return `
                        <div
                            class="wa-contact-row${activeClass}"
                            data-id="${escapeHtml(conversation.id)}"
                            role="button"
                            tabindex="0"
                        >
                            <span class="wa-contact-avatar" aria-hidden="true">${escapeHtml(initials)}</span><span class="wa-contact-content"><span class="wa-contact-top">
                                <span class="wa-contact-name-line">
                                    <span class="wa-contact-name">${escapeHtml(conversationLabel(conversation))}</span>
                                    ${followupBadge}
                                </span>
                                ${viewLeadButton}
                                ${unreadBadge}
                            </span>
                            <span class="wa-contact-time">${escapeHtml(conversation.last_message_human || '')}</span>
                            <span class="wa-contact-number">${escapeHtml(conversation.number || conversation.raw_phone || '-')}</span>
                            <span class="wa-contact-bottom">
                                <span class="wa-contact-message">${escapeHtml(conversation.last_message || '-')}</span>
                            </span></span>
                        </div>
                    `;
                }).join('');

                const showMore = state.hasMore
                    ? `
                        <div class="wa-show-more-wrap">
                            <button
                                type="button"
                                class="ti-btn ti-btn-light wa-show-more"
                                id="wa-show-more"
                                ${state.isLoadingMore ? 'disabled' : ''}
                            >
                                ${state.isLoadingMore ? 'Loading...' : 'Show more'}
                            </button>
                        </div>
                    `
                    : '';

                conversationsEl.innerHTML = rows + showMore;
            };

            const clearChat = () => {
                chatNameEl.textContent = 'Select a conversation';
                chatMetaEl.textContent = '-';
                chatAgentEl.textContent = '-';
                openLeadEl.hidden = true;
                openLeadEl.removeAttribute('href');
                messagesEl.innerHTML = '<div class="wa-empty-state">No conversation selected.</div>';
                setComposerEnabled(false);
                currentCustomerWindow = null;
                windowNoticeEl.style.display = 'none';
                windowNoticeEl.textContent = '';
            };

            const setStatus = (message, type = '') => {
                sendStatusEl.textContent = message || '';
                sendStatusEl.classList.toggle('is-error', type === 'error');
                sendStatusEl.classList.toggle('is-success', type === 'success');
            };

            const setComposerEnabled = (enabled) => {
                messageBodyEl.disabled = !enabled;
                messageTypeEl.disabled = !enabled;
                sendButtonEl.disabled = !enabled;
                renderComposerFields();
            };

            const setGroupEnabled = (element, enabled) => {
                element
                    .querySelectorAll('input, textarea, select')
                    .forEach((field) => {
                        field.disabled = !enabled;
                    });
            };

            const renderComposerFields = () => {
                const type = messageTypeEl.value;
                const hasConversation =
                Boolean(state.selectedId) && !messageTypeEl.disabled;
                const isMedia = ['image', 'video', 'audio'].includes(type);
                const isContact = type === 'contact';
                const isLocation = type === 'location';

                mediaFieldsEl.classList.toggle('is-hidden', !isMedia);
                contactFieldsEl.classList.toggle('is-hidden', !isContact);
                locationFieldsEl.classList.toggle('is-hidden', !isLocation);

                setGroupEnabled(mediaFieldsEl, hasConversation && isMedia);
                setGroupEnabled(contactFieldsEl, hasConversation && isContact);
                setGroupEnabled(locationFieldsEl, hasConversation && isLocation);

                messageBodyEl.placeholder = isMedia
                    ? 'Caption'
                    : (
                        isContact || isLocation
                            ? 'Optional note'
                            : 'Type a message'
                    );
            };

            const loadConversations = async ({
                selectFirst = false,
                silent = false,
                append = false,
                preserveExisting = false,
                offset = 0,
            } = {}) => {
                const query = buildQuery({
                    offset,
                });
                const url = query
                    ? `${endpoints.conversations}?${query}`
                    : endpoints.conversations;

                if (!silent) {
                    conversationsEl.innerHTML = '<div class="wa-empty-state">Loading conversations...</div>';
                }

                const response = await fetch(url, {
                    headers: {
                        'Accept': 'application/json',
                    },
                });

                if (!response.ok) {
                    if (!silent) {
                        conversationsEl.innerHTML = '<div class="wa-empty-state">Unable to load conversations.</div>';
                    }

                    return;
                }

                const payload = await response.json();
                const incoming = payload.data || [];
                if (payload.summary) {
                    document.getElementById('wa-summary-unread').textContent = payload.summary.unread_chats;
                    document.getElementById('wa-summary-messages').textContent = payload.summary.unread_messages;
                    document.getElementById('wa-summary-cases').textContent = payload.summary.on_case;
                    document.getElementById('wa-summary-old').textContent = `${payload.summary.old_unread} inactive over 24h`;
                    // Guarded: the response card markup may be hidden or removed.
                    const responseCard = document.getElementById('wa-summary-response');
                    const responseNote = document.getElementById('wa-summary-response-note');
                    const minutes = payload.summary.avg_first_response_minutes;
                    if (responseCard) {
                        responseCard.textContent = minutes === null || minutes === undefined
                            ? '--'
                            : (minutes >= 60 ? `${(minutes / 60).toFixed(1)}h` : `${Math.round(minutes)}m`);
                    }
                    if (responseNote) {
                        responseNote.textContent =
                            `Last 7 days · ${payload.summary.responded_turns ?? 0} replies · ${payload.summary.awaiting_reply ?? 0} awaiting`;
                    }
                }
                const meta = payload.meta || {};

                mergeConversations(
                    incoming,
                    append
                        ? 'append'
                        : (preserveExisting ? 'preserve' : 'replace')
                );

                state.total = Number(meta.total || state.conversations.length);
                state.nextOffset = state.conversations.length;
                state.hasMore = state.nextOffset < state.total;

                if (
                    state.selectedId
                    && !state.conversations.some((conversation) => conversation.id === state.selectedId)
                ) {
                    state.selectedId = null;
                    clearChat();
                }

                renderConversations();

                if (
                    (selectFirst || (!silent && !state.selectedId))
                    && state.conversations.length
                ) {
                    selectConversation(state.conversations[0].id);
                }
            };

            const loadMoreConversations = async () => {
                if (
                    !state.hasMore
                    || state.isLoadingMore
                ) {
                    return;
                }

                state.isLoadingMore = true;
                renderConversations();

                try {
                    await loadConversations({
                        silent: true,
                        append: true,
                        offset: state.nextOffset,
                    });
                } finally {
                    state.isLoadingMore = false;
                    renderConversations();
                }
            };

            const markRead = async (conversationId) => {
                const response = await fetch(endpointFor(endpoints.read, conversationId), {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                });

                if (!response.ok) {
                    return false;
                }

                const payload = await response.json();
                return Boolean(payload.read_cleared);
            };

            const renderMessages = () => {
                const historyControl = state.hasOlderMessages ? `
                    <div class="wa-show-more-wrap">
                        <button type="button" class="ti-btn ti-btn-sm ti-btn-light" id="wa-load-older"
                            ${state.isLoadingHistory ? 'disabled' : ''}>
                            <i class="ri-history-line" aria-hidden="true"></i>
                            ${state.isLoadingHistory ? 'Loading...' : 'Load older messages'}
                        </button>
                        <div role="status">${escapeHtml(state.historyError)}</div>
                    </div>
                ` : '';
                if (!state.messages.length) {
                    messagesEl.innerHTML = '<div class="wa-empty-state">No messages yet.</div>';
                    return;
                }
                    messagesEl.innerHTML = historyControl + state.messages.map((message) => {
                        const outgoingClass = message.direction === 'outgoing'
                            ? ' is-outgoing'
                            : '';
                        const mediaPreview = message.message_type === 'image' && message.media_url
                            ? `
                                <div class="mt-2">
                                    <a href="${escapeHtml(message.media_url)}" target="_blank" rel="noopener noreferrer">
                                        <img
                                            src="${escapeHtml(message.media_url)}"
                                            alt="Customer image"
                                            class="rounded max-w-xs"
                                            loading="lazy"
                                        >
                                    </a>
                                </div>
                            `
                            : message.inline_media && ['audio', 'video'].includes(message.message_type) && message.media_url
                                ? `<div class="mt-2"><${message.message_type} controls preload="none" class="max-w-xs" src="${escapeHtml(message.media_url)}"></${message.message_type}></div>`
                                : message.inline_media && message.message_type === 'document' && message.media_url
                                    ? `<div class="mt-2"><a href="${escapeHtml(message.media_url)}" target="_blank" rel="noopener noreferrer">Open ${escapeHtml(message.media_file_name || 'document')}</a></div>`
                                    : '';

                        return `
                            <div class="wa-message-row${outgoingClass}" data-message-id="${escapeHtml(message.id)}">
                                <div class="wa-bubble">
                                    <div class="wa-bubble-body">${escapeHtml(message.body || '-')}</div>
                                    ${mediaPreview}
                                    <div class="wa-bubble-meta">
                                        <span>${escapeHtml(message.sender_name || '')}</span>
                                        <span>${escapeHtml(message.message_at || '')}</span>
                                    </div>
                                </div>
                            </div>
                        `;
                    }).join('');
            };

            const loadMessages = async (
                conversationId,
                { silent = false, older = false } = {}
            ) => {
                if (state.isLoadingHistory || (older && !state.historyCursor)) {
                    return;
                }
                const requestId = ++state.messageRequestId;
                const previousHeight = messagesEl.scrollHeight;
                const previousTop = messagesEl.scrollTop;
                const shouldStickToBottom = previousHeight - previousTop - messagesEl.clientHeight < 140;
                if (older) {
                    state.isLoadingHistory = true;
                    state.historyError = '';
                    renderMessages();
                } else if (!silent && !state.messages.length) {
                    messagesEl.innerHTML = '<div class="wa-empty-state">Loading messages...</div>';
                }

                const url = new URL(endpointFor(endpoints.messages, conversationId), window.location.origin);
                if (older) {
                    url.searchParams.set('before_id', state.historyCursor);
                }
                try {
                    const response = await fetch(url, { headers: { 'Accept': 'application/json' } });
                    if (!response.ok) {
                        throw new Error('Unable to load messages.');
                    }
                    const payload = await response.json();
                    if (state.selectedId !== conversationId || requestId !== state.messageRequestId) {
                        return;
                    }

                    const conversation = payload.conversation || {};
                    const incoming = payload.messages || [];
                    const meta = payload.meta || {};
                    const hadHistory = state.hasLoadedHistory;
                    const byId = new Map((older || hadHistory ? state.messages : [])
                        .map((message) => [message.id, message]));
                    incoming.forEach((message) => byId.set(message.id, message));
                    state.messages = [...byId.values()]
                        .filter((message) => !meta.retention_cutoff
                            || message.sort_key.slice(0, 26) >= meta.retention_cutoff)
                        .sort((left, right) => left.sort_key < right.sort_key ? -1 : (left.sort_key > right.sort_key ? 1 : 0));

                    if (hadHistory && state.historyCursor
                        && !state.messages.some((message) => message.id === state.historyCursor)) {
                        state.historyCursor = null;
                        state.hasOlderMessages = false;
                    } else if (older || !hadHistory) {
                        state.historyCursor = meta.next_before_id || null;
                        state.hasOlderMessages = Boolean(meta.has_more);
                    }
                    if (older) {
                        state.hasLoadedHistory = true;
                    }
                    state.isLoadingHistory = false;
                    chatNameEl.textContent = conversationLabel(conversation);
                    chatMetaEl.textContent = conversation.number || conversation.raw_phone || '-';
                    chatAgentEl.textContent = isOperationsInbox
                    ? 'Shared Operations'
                    : (conversation.assigned_user_name || 'Unassigned');
                    openLeadEl.hidden = !conversation.lead_view_url;
                    if (conversation.lead_view_url) openLeadEl.href = conversation.lead_view_url;
                    else openLeadEl.removeAttribute('href');
                    updateCustomerWindow(payload.customer_window);
                    if (!silent) {
                        setStatus('');
                    }
                    renderMessages();
                    if (older) {
                        messagesEl.scrollTop = previousTop + messagesEl.scrollHeight - previousHeight;
                    } else if (!silent || shouldStickToBottom) {
                        messagesEl.scrollTop = messagesEl.scrollHeight;
                    } else {
                        messagesEl.scrollTop = previousTop;
                    }

                    if (!older && await markRead(conversationId)) {
                        loadConversations({ silent: true, preserveExisting: true });
                    }
                } catch (error) {
                    if (state.selectedId !== conversationId || requestId !== state.messageRequestId) {
                        return;
                    }
                    if (older) {
                        state.isLoadingHistory = false;
                        state.historyError = 'Unable to load older messages. Please retry.';
                        renderMessages();
                        messagesEl.scrollTop = previousTop;
                    } else if (!silent) {
                        setStatus('Unable to load messages.', 'error');
                    }
                } finally {
                    if (state.selectedId === conversationId && requestId === state.messageRequestId) {
                        state.isLoadingHistory = false;
                    }
                }
            };

            messagesEl.addEventListener('click', (event) => {
                if (event.target.closest('#wa-load-older')) {
                    loadMessages(state.selectedId, { silent: true, older: true });
                }
            });

            const selectConversation = (conversationId) => {
                openLeadEl.hidden = true;
                openLeadEl.removeAttribute('href');
                state.messageRequestId++;
                state.selectedId = conversationId;
                state.messages = [];
                state.historyCursor = null;
                state.hasOlderMessages = false;
                state.hasLoadedHistory = false;
                state.isLoadingHistory = false;
                state.historyError = '';
                setComposerEnabled(false);
                currentCustomerWindow = null;
                windowNoticeEl.style.display = 'none';
                windowNoticeEl.textContent = '';
                renderConversations();
                loadMessages(conversationId);
            };

            const payloadForComposer = () => {
                const type = messageTypeEl.value;
                const payload = {
                    message_type: type,
                    message: messageBodyEl.value.trim(),
                };

                if (['image', 'video', 'audio'].includes(type)) {
                    payload.media_url = mediaUrlEl.value.trim();
                    payload.caption = mediaCaptionEl.value.trim() || payload.message;
                }

                if (type === 'contact') {
                    payload.contacts = [{
                        name: {
                            formatted_name: contactNameEl.value.trim(),
                        },
                        phones: [{
                            phone: contactPhoneEl.value.trim(),
                            type: 'CELL',
                        }],
                    }];
                }

                if (type === 'location') {
                    payload.latitude = locationLatitudeEl.value;
                    payload.longitude = locationLongitudeEl.value;
                    payload.name = locationNameEl.value.trim();
                    payload.address = locationAddressEl.value.trim();
                }

                return payload;
            };

            const resetComposer = () => {
                messageBodyEl.value = '';
                mediaUrlEl.value = '';
                mediaCaptionEl.value = '';
                contactNameEl.value = '';
                contactPhoneEl.value = '';
                locationLatitudeEl.value = '';
                locationLongitudeEl.value = '';
                locationNameEl.value = '';
                locationAddressEl.value = '';
            };
           
            const operationsReplyIds = new Map();
            const sendingOperationsReplies = new Set();

            const sendCurrentMessage = async () => {
                const conversationId = state.selectedId;

                if (!conversationId || !currentCustomerWindow || sendingOperationsReplies.has(conversationId)) {
                    return;
                }

                // Client-side validation; backend guard is authoritative.
                const expiresAt = currentCustomerWindow.expires_at
                    ? new Date(currentCustomerWindow.expires_at).getTime()
                    : NaN;

                if (
                    !currentCustomerWindow.open ||
                    !Number.isFinite(expiresAt) ||
                    Date.now() >= expiresAt
                ) {
                    updateCustomerWindow({
                        ...currentCustomerWindow,
                        open: false,
                        reason: 'expired',
                    });
                    return;
                }

                setStatus('Sending...');
                sendButtonEl.disabled = true;
                if (isOperationsInbox) sendingOperationsReplies.add(conversationId);

                try {
                    const body = payloadForComposer();
                    const replyKey = isOperationsInbox ? conversationId + ':' + JSON.stringify(body) : null;
                    if (replyKey) {
                        if (!operationsReplyIds.has(replyKey)) operationsReplyIds.set(replyKey, crypto.randomUUID());
                        body.request_id = operationsReplyIds.get(replyKey);
                    }

                    const response = await fetch(
                        endpointFor(endpoints.send, conversationId),
                        {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': csrfToken,
                            },
                            body: JSON.stringify(body),
                        }
                    );

                    const payload = await response.json().catch(() => ({}));
                    if (replyKey && (payload.success === true || response.status === 422)) {
                        operationsReplyIds.delete(replyKey);
                    }

                    // Do not update another chat if user switched during sending.
                    if (state.selectedId !== conversationId) {
                        return;
                    }

                    if (!response.ok || payload.success === false || (replyKey && payload.success !== true)) {
                        setStatus(
                            payload.message || 'Unable to send message.',
                            'error'
                        );

                        if (payload.code === 'CUSTOMER_WINDOW_CLOSED') {
                            updateCustomerWindow(payload.customer_window);
                        } else {
                            updateCustomerWindow(currentCustomerWindow);
                        }

                        return;
                    }

                    resetComposer();
                    setStatus('Sent', 'success');

                    await loadMessages(conversationId);

                    if (state.selectedId === conversationId) {
                        await loadConversations({
                            silent: true,
                            preserveExisting: true,
                        });

                        updateCustomerWindow(currentCustomerWindow);
                    }
                } catch (error) {
                    if (state.selectedId === conversationId) {
                        setStatus(
                            'Network error. Please check message delivery before retrying.',
                            'error'
                        );

                        updateCustomerWindow(currentCustomerWindow);
                    }
                } finally {
                    sendingOperationsReplies.delete(conversationId);
                }
            };

            const pollInbox = async () => {
                if (document.hidden || state.isPolling) {
                    return;
                }

                state.isPolling = true;

                try {
                    const selectedId = state.selectedId;

                    await loadConversations({
                        silent: true,
                        preserveExisting: true,
                    });

                    if (selectedId && state.selectedId === selectedId) {
                        await loadMessages(selectedId, { silent: true });
                    }
                } finally {
                    state.isPolling = false;
                }
            };

            const startPolling = () => {
                if (state.pollTimer) {
                    window.clearInterval(state.pollTimer);
                }

                state.pollTimer = window.setInterval(
                    pollInbox,
                    pollIntervalMs
                );
            };

            conversationsEl.addEventListener('click', (event) => {
                if (event.target.closest('.wa-view-lead')) {
                    return;
                }

                const showMoreButton = event.target.closest('#wa-show-more');

                if (showMoreButton) {
                    loadMoreConversations();
                    return;
                }

                const row = event.target.closest('.wa-contact-row');

                if (!row) {
                    return;
                }

                selectConversation(row.dataset.id);
            });

            conversationsEl.addEventListener('keydown', (event) => {
                if (
                    event.target.closest('.wa-view-lead')
                    || !['Enter', ' '].includes(event.key)
                ) {
                    return;
                }

                const row = event.target.closest('.wa-contact-row');

                if (!row) {
                    return;
                }

                event.preventDefault();
                selectConversation(row.dataset.id);
            });

            searchEl.addEventListener('input', () => {
                window.clearTimeout(state.searchTimer);
                state.searchTimer = window.setTimeout(() => {
                    loadConversations({ selectFirst: true });
                }, 250);
            });

            statusEl.addEventListener('change', () => {
                loadConversations({ selectFirst: true });
            });

            agentEl.addEventListener('change', () => {
                loadConversations({ selectFirst: true });
            });

            messageTypeEl.addEventListener('change', renderComposerFields);

            sendFormEl.addEventListener('submit', (event) => {
                event.preventDefault();
                sendCurrentMessage();
            });

            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) {
                    pollInbox();
                }
            });

            setComposerEnabled(false);
            loadConversations({ selectFirst: true });
            startPolling();

            window.setInterval(() => {
                if (
                    !state.selectedId ||
                    !currentCustomerWindow ||
                    !currentCustomerWindow.expires_at
                ) {
                    return;
                }

                const expiresAt = new Date(
                    currentCustomerWindow.expires_at
                ).getTime();

                if (
                    currentCustomerWindow.open &&
                    Number.isFinite(expiresAt) &&
                    Date.now() >= expiresAt
                ) {
                    updateCustomerWindow({
                        ...currentCustomerWindow,
                        open: false,
                        reason: 'expired',
                    });
                }
            }, 1000);

        })();
    </script>
@endsection
