<?php

namespace App\Console\Commands;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeSource;
use App\Models\Product;
use App\Services\Knowledge\KnowledgeRetrievalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Offline retrieval evaluation (no AI call, no customer data, read-only).
 * Cases file: JSON list of {"name", "product_ids": [...], "state": {...},
 * "expected": [item_key, ...]}. Reports precision/recall per case and the
 * retrieved characters against sending every published Drive item. Real
 * token savings must come from provider-reported usage, not this estimate.
 */
class EvaluateKnowledgeRetrieval extends Command
{
    protected $signature = 'ai:knowledge-retrieval-eval {cases : Path to the JSON cases file}';

    protected $description = 'Evaluate knowledge retrieval relevance and prompt size offline (read-only).';

    public function handle(KnowledgeRetrievalService $retrieval): int
    {
        if (!Schema::hasTable('ai_knowledge_items') || !Schema::hasColumn('ai_knowledge_items', 'scope_level')) {
            $this->error('Knowledge tables are not migrated.');

            return self::FAILURE;
        }

        $path = (string) $this->argument('cases');
        $cases = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (!is_array($cases) || !array_is_list($cases) || $cases === []) {
            $this->error('The cases file must be a non-empty JSON list.');

            return self::FAILURE;
        }

        $baselineChars = (int) AiKnowledgeItem::query()->published()
            ->whereHas('source', fn ($query) => $query->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE))
            ->get(['title', 'content'])
            ->sum(fn ($item) => mb_strlen($item->title.': '.$item->content) + 3);
        $rows = [];
        $totals = ['precision' => 0.0, 'recall' => 0.0, 'chars' => 0];

        foreach ($cases as $index => $case) {
            $products = Product::query()->whereIn('id', (array) ($case['product_ids'] ?? []))->get();
            $result = $retrieval->retrieve($products, is_array($case['state'] ?? null) ? $case['state'] : []);
            $retrieved = array_column($result['items'], 'item_key');
            $expected = array_values(array_filter((array) ($case['expected'] ?? []), 'is_string'));
            $hits = count(array_intersect($retrieved, $expected));
            $precision = $retrieved === [] ? ($expected === [] ? 1.0 : 0.0) : $hits / count($retrieved);
            $recall = $expected === [] ? 1.0 : $hits / count($expected);
            $chars = mb_strlen((string) $result['text']);

            $totals['precision'] += $precision;
            $totals['recall'] += $recall;
            $totals['chars'] += $chars;
            $rows[] = [
                (string) ($case['name'] ?? 'case '.($index + 1)),
                count($retrieved),
                number_format($precision, 2),
                number_format($recall, 2),
                $chars,
            ];
        }

        $count = count($cases);
        $this->table(['Case', 'Items', 'Precision', 'Recall', 'Chars'], $rows);
        $this->info(json_encode([
            'cases' => $count,
            'mean_precision' => round($totals['precision'] / $count, 3),
            'mean_recall' => round($totals['recall'] / $count, 3),
            'mean_retrieved_chars' => (int) round($totals['chars'] / $count),
            'all_published_drive_chars' => $baselineChars,
            'note' => 'Character estimate only; measure tokens from provider usage in staging.',
        ], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
