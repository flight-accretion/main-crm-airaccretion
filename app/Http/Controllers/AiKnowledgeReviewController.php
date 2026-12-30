<?php

namespace App\Http\Controllers;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeSource;
use App\Models\MetaCatalogProduct;
use App\Models\Product;
use App\Services\Knowledge\KnowledgePageMappingService;
use App\Services\Knowledge\KnowledgeReviewService;
use App\Services\WhatsApp\WhatsAppAiSalesLearningService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp AI knowledge review (OWNER_ROLES / ADMIN_ROLES via route middleware).
 */
class AiKnowledgeReviewController extends Controller
{
    private KnowledgeReviewService $review;

    public function __construct(KnowledgeReviewService $review)
    {
        $this->review = $review;
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:pending_review,pending_mapping,approved,rejected,retired'],
            'type' => ['nullable', 'in:company,service,product,faq_policy,sales_guidance,sales_technique'],
            'scope' => ['nullable', 'in:drive,learning'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $ready = Schema::hasTable('ai_knowledge_items') && Schema::hasColumn('ai_knowledge_items', 'mapping_status');
        $status = $validated['status'] ?? 'pending_review';
        $scope = $validated['scope'] ?? 'drive';
        $inScope = fn ($query) => $this->scopeItems($query, $scope);

        $items = $ready
            ? $inScope(AiKnowledgeItem::query())
                ->where('approval_status', $status)
                ->when($validated['type'] ?? null, fn ($query, $type) => $query->where('knowledge_type', $type))
                ->when($validated['q'] ?? null, fn ($query, $q) => $query->where(fn ($inner) => $inner
                    ->where('title', 'like', '%'.$q.'%')->orWhere('city', 'like', '%'.$q.'%')))
                ->orderByDesc('updated_at')
                ->paginate(25)
                ->withQueryString()
            : null;

        $sources = $ready
            ? AiKnowledgeSource::query()
                ->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE)
                ->selectRaw('document_kind, sync_status, count(*) as total')
                ->groupBy('document_kind', 'sync_status')
                ->get()
            : collect();

        $statusCounts = $ready
            ? $inScope(AiKnowledgeItem::query())
                ->selectRaw('approval_status, count(*) as total')
                ->groupBy('approval_status')
                ->pluck('total', 'approval_status')
            : collect();

        $catalogCounts = Schema::hasTable('meta_catalog_products')
            ? MetaCatalogProduct::query()->selectRaw('mapping_status, count(*) as total')->groupBy('mapping_status')->pluck('total', 'mapping_status')
            : collect();

        return response()->view('admin.pages.ai-knowledge.review-index', [
            'ready' => $ready,
            'items' => $items,
            'sources' => $sources,
            'statusCounts' => $statusCounts,
            'catalogCounts' => $catalogCounts,
            'filters' => ['status' => $status, 'type' => $validated['type'] ?? null, 'q' => $validated['q'] ?? null, 'scope' => $scope],
            'learningRun' => Schema::hasTable('ai_knowledge_sync_runs')
                ? \Illuminate\Support\Facades\DB::table('ai_knowledge_sync_runs')->where('provider', WhatsAppAiSalesLearningService::RUN_PROVIDER)->orderByDesc('started_at')->first()
                : null,
            'learningEnabled' => WhatsAppAiSalesLearningService::enabled(),
            'lastRun' => Schema::hasTable('ai_knowledge_sync_runs')
                ? \Illuminate\Support\Facades\DB::table('ai_knowledge_sync_runs')->where('provider', '<>', WhatsAppAiSalesLearningService::RUN_PROVIDER)->orderByDesc('started_at')->first()
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(AiKnowledgeItem $item)
    {
        abort_unless($this->reviewable($item), 404);

        return response()->view('admin.pages.ai-knowledge.review-show', [
            'item' => $item,
            'source' => $item->source,
            'revisions' => $item->revisions()->orderByDesc('version')->limit(20)->get(),
            'canApprove' => $this->review->canApprove($item),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function decide(Request $request, AiKnowledgeItem $item)
    {
        abort_unless($this->reviewable($item), 404);

        $validated = $request->validate([
            'action' => ['required', 'in:'.implode(',', KnowledgeReviewService::ACTIONS)],
            'note' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $this->review->decide($item, $validated['action'], $request->user(), $validated['note'] ?? null, (int) $validated['version']);
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.ai-knowledge.show', $item)
            ->with('success', 'Review decision recorded.');
    }

    /** Source pages that need a CRM product, and the pages already confirmed. */
    public function pages(Request $request, KnowledgePageMappingService $mapping)
    {
        $validated = $request->validate([
            'view' => ['nullable', 'in:pending,confirmed'],
            'q' => ['nullable', 'string', 'max:200'],
        ]);
        $view = $validated['view'] ?? 'pending';
        if ($view === 'confirmed') {
            $pages = $mapping->confirmedPages()
                ->when($validated['q'] ?? null, fn ($query, $q) => $query->where('source_url', 'like', '%'.$q.'%'))
                ->orderByDesc('reviewed_at')->paginate(25)->withQueryString();
            $rows = [];
            $urls = $pages->pluck('source_url')->all();
        } else {
            $all = $mapping->pendingPageUrls($validated['q'] ?? null);
            $current = LengthAwarePaginator::resolveCurrentPage();
            $urls = $all->forPage($current, 15)->values()->all();
            $pages = (new LengthAwarePaginator($urls, $all->count(), 15, $current, ['path' => $request->url()]))->withQueryString();
            $rows = $mapping->pendingPages($urls);
        }

        return response()->view('admin.pages.ai-knowledge.page-mapping', [
            'view' => $view,
            'pages' => $pages,
            'rows' => $rows,
            'versions' => $mapping->versions($urls),
            'products' => Product::query()->where('status', 1)->orderBy('product')->get(['id', 'product']),
            'q' => $validated['q'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function decidePage(Request $request, KnowledgePageMappingService $mapping)
    {
        $validated = $request->validate([
            'action' => ['required', 'in:confirm,withdraw'],
            'url' => ['required', 'string', 'max:2000'],
            'product_id' => ['required_if:action,confirm', 'nullable', 'uuid'],
            'cities' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'integer', 'min:0'],
        ]);

        try {
            $counts = $validated['action'] === 'confirm'
                ? $mapping->confirm($validated['url'], $validated['product_id'], explode(',', (string) ($validated['cities'] ?? '')), $request->user(), $validated['note'] ?? null, (int) $validated['version'])
                : $mapping->withdraw($validated['url'], $request->user(), (string) ($validated['note'] ?? ''), (int) $validated['version']);
        } catch (DomainException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        $change = $counts['published_product_items_after'] - $counts['published_product_items_before'];

        return back()->with('success', sprintf(
            '%s %d items checked, %d %s.',
            $validated['action'] === 'confirm' ? 'Page confirmed.' : 'Page mapping withdrawn.',
            $counts['items_checked'],
            abs($change),
            $change < 0 ? 'unpublished' : 'published'
        ).($counts['needs_drive_document'] > 0 ? ' '.$counts['needs_drive_document'].' need their Drive document processed again.' : ''));
    }

    /**
     * Drive knowledge, or techniques from the weekly sales learning source.
     */
    private function scopeItems($query, string $scope)
    {
        return $scope === 'learning'
            ? $query->where('knowledge_type', 'sales_technique')
                ->whereHas('source', fn ($inner) => $inner->where('source_key', WhatsAppAiSalesLearningService::SOURCE_KEY))
            : $query->whereHas('source', fn ($inner) => $inner->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE));
    }

    private function reviewable(AiKnowledgeItem $item): bool
    {
        $source = $item->source;

        return $source !== null && (
            $source->provider === AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE
            || ($source->source_key === WhatsAppAiSalesLearningService::SOURCE_KEY && $item->knowledge_type === 'sales_technique')
        );
    }
}
