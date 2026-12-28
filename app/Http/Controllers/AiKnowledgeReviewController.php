<?php

namespace App\Http\Controllers;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeSource;
use App\Models\MetaCatalogProduct;
use App\Services\Knowledge\KnowledgeReviewService;
use App\Services\WhatsApp\WhatsAppAiSalesLearningService;
use DomainException;
use Illuminate\Http\Request;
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
