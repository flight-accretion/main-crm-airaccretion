@extends('admin.layouts.header')

@section('content')
<link rel="stylesheet" href="{{ asset('assets/admin/css/crm/ai-knowledge/ai-knowledge-review.css') }}">

@php
    $statusLabels = [
        'pending_review' => 'Needs review',
        'pending_mapping' => 'Needs mapping',
        'approved' => 'Published',
        'rejected' => 'Rejected',
        'retired' => 'Retired',
    ];
    $isLearning = ($filters['scope'] ?? 'drive') === 'learning';
    $typeOptions = $isLearning ? ['sales_technique'] : ['company', 'service', 'product', 'faq_policy', 'sales_guidance'];
@endphp

<div class="ai-knowledge-page" data-ai-knowledge-review>
    <div class="ai-knowledge-header">
        <div>
            <h1 class="ai-knowledge-title">WhatsApp AI knowledge review</h1>
            <p class="ai-knowledge-subtitle">Website knowledge imported from the n8n collector, and sales techniques learned from successful conversations. Only published items reach the Sales WhatsApp AI.</p>
        </div>
    </div>

    <nav class="ai-knowledge-scope" aria-label="Knowledge source" data-ai-knowledge-scope>
        <a href="{{ route('admin.ai-knowledge.index', ['scope' => 'drive']) }}" class="ai-knowledge-stat {{ $isLearning ? '' : 'is-active' }}" @unless($isLearning) aria-current="page" @endunless>Website knowledge (Drive)</a>
        <a href="{{ route('admin.ai-knowledge.index', ['scope' => 'learning']) }}" class="ai-knowledge-stat {{ $isLearning ? 'is-active' : '' }}" @if($isLearning) aria-current="page" @endif data-ai-knowledge-scope-learning>Learned sales techniques</a>
    </nav>

    @unless($isLearning)
        <p><a href="{{ route('admin.ai-knowledge.pages') }}" data-ai-knowledge-pages-link>Map website pages to CRM products</a></p>
    @endunless

    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
    @endif

    @if(!$ready)
        <div class="alert alert-warning" role="status">Knowledge tables are not migrated yet.</div>
    @else
        <section class="ai-knowledge-summary" aria-label="Summary">
            @foreach($statusLabels as $key => $label)
                <a href="{{ route('admin.ai-knowledge.index', ['status' => $key, 'scope' => $filters['scope'] ?? 'drive']) }}"
                   class="ai-knowledge-stat {{ $filters['status'] === $key ? 'is-active' : '' }}"
                   data-ai-knowledge-status="{{ $key }}">
                    <span class="ai-knowledge-stat__value">{{ (int) ($statusCounts[$key] ?? 0) }}</span>
                    <span class="ai-knowledge-stat__label">{{ $label }}</span>
                </a>
            @endforeach
        </section>

        @if($isLearning)
        <div class="ai-knowledge-panels">
            <section class="card ai-knowledge-panel" aria-labelledby="ai-knowledge-learning-title" data-ai-knowledge-learning-panel>
                <h2 id="ai-knowledge-learning-title" class="ai-knowledge-panel__title">Sales learning</h2>
                <p>Learning is <strong>{{ $learningEnabled ? 'enabled' : 'disabled' }}</strong>. Generic techniques publish automatically; anything mentioning products, places, schedules, safety or policies waits here for review.</p>
                @if($learningRun)
                    <p>Last run: <strong>{{ $learningRun->status }}</strong>, {{ \Carbon\Carbon::parse($learningRun->started_at)->timezone('Asia/Kolkata')->format('d-M-Y h:i A') }} IST</p>
                    @php($runCounts = (array) json_decode((string) $learningRun->counts, true))
                    <p>Published {{ (int) ($runCounts['published'] ?? 0) }}, for review {{ (int) ($runCounts['pending_review'] ?? 0) }}, rejected {{ (int) ($runCounts['rejected'] ?? 0) }}, duplicates {{ (int) ($runCounts['duplicates'] ?? 0) }}.</p>
                @else
                    <p>No learning run yet.</p>
                @endif
                <p class="ai-knowledge-hint">Roll back a run: <code>php artisan ai:learning-retire --run=&lt;run id&gt; --reason="..."</code></p>
            </section>
        </div>
        @else
        <div class="ai-knowledge-panels">
            <section class="card ai-knowledge-panel" aria-labelledby="ai-knowledge-sync-title">
                <h2 id="ai-knowledge-sync-title" class="ai-knowledge-panel__title">Drive sync</h2>
                @if($lastRun)
                    <p>Last run: <strong>{{ $lastRun->status }}</strong>, {{ \Carbon\Carbon::parse($lastRun->started_at)->timezone('Asia/Kolkata')->format('d-M-Y h:i A') }} IST</p>
                @else
                    <p>No synchronization has run yet.</p>
                @endif
                <table class="table ai-knowledge-mini-table">
                    <thead><tr><th scope="col">Document</th><th scope="col">Status</th><th scope="col">Sources</th></tr></thead>
                    <tbody>
                    @forelse($sources as $row)
                        <tr><td>{{ $row->document_kind ?? 'unknown' }}</td><td>{{ $row->sync_status }}</td><td>{{ $row->total }}</td></tr>
                    @empty
                        <tr><td colspan="3">No Drive sources yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>

            <section class="card ai-knowledge-panel" aria-labelledby="ai-knowledge-catalog-title">
                <h2 id="ai-knowledge-catalog-title" class="ai-knowledge-panel__title">Meta Catalog mapping</h2>
                @if($catalogCounts->isEmpty())
                    <p>No catalog synchronization yet.</p>
                @else
                    <table class="table ai-knowledge-mini-table">
                        <thead><tr><th scope="col">Mapping</th><th scope="col">Catalog items</th></tr></thead>
                        <tbody>
                        @foreach($catalogCounts as $mapping => $total)
                            <tr><td>{{ $mapping }}</td><td>{{ $total }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                    <p class="ai-knowledge-hint">Full list: <code>php artisan meta:catalog-mapping-report</code></p>
                @endif
            </section>
        </div>
        @endif

        <form method="GET" action="{{ route('admin.ai-knowledge.index') }}" class="ai-knowledge-filters">
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
            <input type="hidden" name="scope" value="{{ $filters['scope'] ?? 'drive' }}">
            <label for="ai-knowledge-type">Type</label>
            <select id="ai-knowledge-type" name="type" class="form-control">
                <option value="">All types</option>
                @foreach($typeOptions as $type)
                    <option value="{{ $type }}" {{ $filters['type'] === $type ? 'selected' : '' }}>{{ $type }}</option>
                @endforeach
            </select>
            <label for="ai-knowledge-q">Search</label>
            <input id="ai-knowledge-q" type="search" name="q" value="{{ $filters['q'] }}" class="form-control" placeholder="Title or city">
            <button type="submit" class="ti-btn ti-btn-primary-full">Filter</button>
        </form>

        <div class="table-responsive">
            <table class="table ai-knowledge-table" data-ai-knowledge-table>
                <thead>
                    <tr>
                        <th scope="col">Title</th>
                        <th scope="col">Type</th>
                        <th scope="col">City</th>
                        <th scope="col">Mapping</th>
                        <th scope="col">Reason</th>
                        <th scope="col">Verified</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($items as $item)
                    <tr>
                        <td><a href="{{ route('admin.ai-knowledge.show', $item) }}">{{ $item->title }}</a></td>
                        <td>{{ $item->knowledge_type }}</td>
                        <td>{{ $item->city ?? '-' }}</td>
                        <td><span class="ai-knowledge-badge ai-knowledge-badge--{{ $item->mapping_status }}">{{ $item->mapping_status ?? '-' }}</span></td>
                        <td>{{ data_get($item->metadata, 'status_reason', '-') }}</td>
                        <td>{{ optional($item->verified_at)->timezone('Asia/Kolkata')->format('d-M-Y') ?? '-' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">Nothing in this list.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        {{ $items->links() }}
    @endif
</div>
@endsection
