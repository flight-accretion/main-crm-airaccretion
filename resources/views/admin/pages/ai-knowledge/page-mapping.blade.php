@extends('admin.layouts.header')

@section('content')
<link rel="stylesheet" href="{{ asset('assets/admin/css/crm/ai-knowledge/ai-knowledge-review.css') }}">

@php
    $statusLabels = [
        'ready_on_reprocess' => 'Already verified by the catalog',
        'partly_ready' => 'Partly verified',
        'conflict_or_ambiguous' => 'City, service or product conflict',
        'needs_owner_decision' => 'Needs a decision',
    ];
    $basisLabels = [
        'approved_url_folder' => 'approved catalog folder',
        'page_address_words' => 'words in the page address',
        'service_family_and_city' => 'same service and city',
    ];
@endphp

<div class="ai-knowledge-page" data-ai-knowledge-pages>
    <p><a href="{{ route('admin.ai-knowledge.index') }}">&larr; Back to knowledge review</a></p>
    <div>
        <h1 class="ai-knowledge-title">Map website pages to CRM products</h1>
        <p class="ai-knowledge-subtitle">One decision covers every service and product fact of the page. Suggestions are never applied by themselves. Leave a page unmapped if it covers several products. Policy, FAQ and guidance items still need their own review.</p>
    </div>

    <nav class="ai-knowledge-scope" aria-label="Pages">
        <a href="{{ route('admin.ai-knowledge.pages') }}" class="ai-knowledge-stat {{ $view === 'pending' ? 'is-active' : '' }}">Pages to map</a>
        <a href="{{ route('admin.ai-knowledge.pages', ['view' => 'confirmed']) }}" class="ai-knowledge-stat {{ $view === 'confirmed' ? 'is-active' : '' }}">Confirmed pages</a>
    </nav>

    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <form method="GET" action="{{ route('admin.ai-knowledge.pages') }}" class="ai-knowledge-filters">
        <input type="hidden" name="view" value="{{ $view }}">
        <label for="ai-knowledge-page-q">Page address</label>
        <input id="ai-knowledge-page-q" type="search" name="q" value="{{ $q }}" class="form-control">
        <button type="submit" class="ti-btn ti-btn-primary-full">Filter</button>
    </form>

    @if($view === 'confirmed')
        @forelse($pages as $page)
            <section class="card ai-knowledge-panel" data-ai-knowledge-confirmed-page>
                <h2 class="ai-knowledge-panel__title"><a href="{{ $page->source_url }}" target="_blank" rel="noopener noreferrer">{{ $page->source_url }}</a></h2>
                <p>{{ optional($page->product)->product ?? 'CRM product missing' }}; places: {{ implode(', ', (array) data_get($page->metadata, 'cities', [])) ?: 'not limited' }}; confirmed {{ optional($page->reviewed_at)->timezone('Asia/Kolkata')->format('d-M-Y h:i A') }} IST{{ $page->review_note ? ': '.$page->review_note : '' }}</p>
                <form method="POST" action="{{ route('admin.ai-knowledge.pages.decide') }}" class="ai-knowledge-filters">
                    @csrf
                    <input type="hidden" name="action" value="withdraw">
                    <input type="hidden" name="url" value="{{ $page->source_url }}">
                    <input type="hidden" name="version" value="{{ $page->version }}">
                    <label for="withdraw-{{ $page->id }}">Reason</label>
                    <input id="withdraw-{{ $page->id }}" name="note" maxlength="2000" required class="form-control">
                    <button type="submit" class="ti-btn ti-btn-outline-danger">Withdraw mapping</button>
                </form>
            </section>
        @empty
            <p>No confirmed pages.</p>
        @endforelse
    @else
        @forelse($rows as $row)
            @php($id = 'page-'.$loop->index)
            <section class="card ai-knowledge-panel" data-ai-knowledge-pending-page>
                <h2 class="ai-knowledge-panel__title"><a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer">{{ $row['url'] }}</a></h2>
                <p>
                    <span class="ai-knowledge-badge">{{ $statusLabels[$row['status']] ?? $row['status'] }}</span>
                    {{ $row['pending_items'] }} pending items{{ $row['ready_items'] ? ', '.$row['ready_items'].' already verified' : '' }}{{ $row['policy_review_items'] ? ', '.$row['policy_review_items'].' also need policy review' : '' }}.
                    Cities stated: {{ implode(', ', $row['cities']) ?: 'none' }}. Services: {{ implode(', ', $row['services']) ?: 'none' }}.
                </p>
                <p class="ai-knowledge-hint">For example: {{ implode('; ', $row['sample_titles']) }}{{ $row['notes'] ? ' ('.implode(', ', $row['notes']).')' : '' }}</p>
                @if($row['suggestions'])
                    <p>Suggested: @foreach($row['suggestions'] as $suggestion){{ $loop->first ? '' : '; ' }}<strong>{{ $suggestion['product'] }}</strong> ({{ $basisLabels[$suggestion['basis']] }}{{ $suggestion['cities'] ? ': '.implode(', ', $suggestion['cities']) : '' }})@endforeach</p>
                @endif
                <form method="POST" action="{{ route('admin.ai-knowledge.pages.decide') }}" class="ai-knowledge-filters">
                    @csrf
                    <input type="hidden" name="action" value="confirm">
                    <input type="hidden" name="url" value="{{ $row['url'] }}">
                    <input type="hidden" name="version" value="{{ $versions[$row['url']] ?? 0 }}">
                    <label for="{{ $id }}-product">CRM product</label>
                    <select id="{{ $id }}-product" name="product_id" required class="form-control">
                        <option value="">Choose</option>
                        @foreach($products as $product)
                            <option value="{{ $product->id }}">{{ $product->product }}</option>
                        @endforeach
                    </select>
                    <label for="{{ $id }}-cities">Places, separated by commas</label>
                    <input id="{{ $id }}-cities" name="cities" maxlength="500" class="form-control" placeholder="bagdogra, gangtok">
                    <label for="{{ $id }}-note">Note</label>
                    <input id="{{ $id }}-note" name="note" maxlength="2000" class="form-control">
                    <button type="submit" class="ti-btn ti-btn-success-full">Confirm page</button>
                </form>
            </section>
        @empty
            <p>No pages are waiting for a mapping.</p>
        @endforelse
    @endif

    {{ $pages->links() }}
</div>
@endsection
