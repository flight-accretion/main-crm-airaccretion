@extends('admin.layouts.header')

@section('content')
<link rel="stylesheet" href="{{ asset('assets/admin/css/crm/ai-knowledge/ai-knowledge-review.css') }}">

@php
    $evidence = (array) data_get($item->metadata, 'evidence', []);
    $maxAgeDays = (int) config('ai_knowledge.freshness.max_age_days', 21);
    $isFresh = $item->verified_at && $item->verified_at->greaterThanOrEqualTo(now()->subDays($maxAgeDays));
    $isReviewArtifact = str_starts_with((string) $item->item_key, 'review:');
    $isTechnique = $item->knowledge_type === 'sales_technique';
    // Only web links are rendered as links (never javascript: or data: URLs).
    $safeUrl = preg_match('~^https?://~i', (string) $item->source_url) ? $item->source_url : null;
@endphp

<div class="ai-knowledge-page" data-ai-knowledge-item="{{ $item->id }}">
    <p><a href="{{ route('admin.ai-knowledge.index', ['status' => $item->approval_status, 'scope' => $isTechnique ? 'learning' : 'drive']) }}">&larr; Back to the list</a></p>

    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
    @endif

    <h1 class="ai-knowledge-title">{{ $item->title }}</h1>

    <dl class="ai-knowledge-facts">
        <div><dt>Status</dt><dd data-ai-knowledge-current-status>{{ $item->approval_status }}</dd></div>
        <div><dt>Type</dt><dd>{{ $item->knowledge_type }}</dd></div>
        <div><dt>Mapping</dt><dd>{{ $item->mapping_status ?? '-' }} {{ $item->scope_level ? '('.$item->scope_level.')' : '' }}</dd></div>
        <div><dt>City</dt><dd>{{ $item->city ?? '-' }}</dd></div>
        <div><dt>Service / product (from n8n)</dt><dd>{{ data_get($item->metadata, 'service_name', '-') }} / {{ data_get($item->metadata, 'product_name') ?? '-' }}</dd></div>
        <div><dt>Verified</dt><dd>{{ optional($item->verified_at)->timezone('Asia/Kolkata')->format('d-M-Y h:i A') ?? '-' }} {{ $isFresh ? '' : '(expired: not used by the AI)' }}</dd></div>
        <div><dt>Reason</dt><dd>{{ data_get($item->metadata, 'status_reason', '-') }}</dd></div>
        @if($isTechnique)
        <div><dt>Learning run</dt><dd>{{ data_get($item->metadata, 'learning_run_id') ?? '-' }}</dd></div>
        @endif
        <div><dt>Mapping notes</dt><dd>{{ implode(', ', (array) data_get($item->metadata, 'mapping_notes', [])) ?: '-' }}</dd></div>
        <div><dt>Page</dt><dd>@if($safeUrl)<a href="{{ $safeUrl }}" target="_blank" rel="noopener noreferrer">{{ $safeUrl }}</a>@else {{ $item->source_url ?: '-' }} @endif</dd></div>
    </dl>

    <div class="ai-knowledge-compare">
        <section class="card ai-knowledge-panel">
            <h2 class="ai-knowledge-panel__title">Knowledge text</h2>
            <p class="ai-knowledge-text">{{ $item->content }}</p>
        </section>
        <section class="card ai-knowledge-panel">
            <h2 class="ai-knowledge-panel__title">Evidence from the page</h2>
            @forelse($evidence as $quote)
                <blockquote class="ai-knowledge-quote">{{ $quote }}</blockquote>
            @empty
                <p>No evidence recorded.</p>
            @endforelse
        </section>
    </div>

    <section class="card ai-knowledge-panel" aria-labelledby="ai-knowledge-decision-title">
        <h2 id="ai-knowledge-decision-title" class="ai-knowledge-panel__title">Decision</h2>
        @if($isReviewArtifact)
            <p>This comes from an n8n review document. Review documents are never published as customer-facing knowledge.</p>
        @elseif(!$canApprove && in_array($item->approval_status, ['pending_review', 'pending_mapping'], true))
            <p>This item cannot be published yet: it needs a verified product or service mapping. You can still reject it.</p>
        @endif

        <form method="POST" action="{{ route('admin.ai-knowledge.decide', $item) }}" class="ai-knowledge-decision" data-ai-knowledge-decision>
            @csrf
            <input type="hidden" name="version" value="{{ $item->version }}">
            <label for="ai-knowledge-note">Note (required to reject or retire)</label>
            <textarea id="ai-knowledge-note" name="note" rows="3" maxlength="2000" class="form-control"></textarea>
            <div class="ai-knowledge-actions">
                @if($canApprove)
                    <button type="submit" name="action" value="approve" class="ti-btn ti-btn-success-full">Approve and publish</button>
                @endif
                @if(in_array($item->approval_status, ['pending_review', 'pending_mapping'], true))
                    <button type="submit" name="action" value="reject" class="ti-btn ti-btn-danger-full">Reject</button>
                @endif
                @if($item->approval_status === 'approved')
                    <button type="submit" name="action" value="retire" class="ti-btn ti-btn-outline-danger">Retire</button>
                @endif
            </div>
        </form>
    </section>

    <section class="card ai-knowledge-panel">
        <h2 class="ai-knowledge-panel__title">History</h2>
        <table class="table ai-knowledge-mini-table">
            <thead><tr><th scope="col">Version</th><th scope="col">Change</th><th scope="col">When</th></tr></thead>
            <tbody>
            @foreach($revisions as $revision)
                <tr>
                    <td>{{ $revision->version }}</td>
                    <td>{{ $revision->change_reason }}</td>
                    <td>{{ optional($revision->created_at)->timezone('Asia/Kolkata')->format('d-M-Y h:i A') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </section>
</div>
@endsection
