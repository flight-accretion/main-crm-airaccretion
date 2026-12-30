<?php

namespace App\Console\Commands;

use App\Models\MetaCatalogProduct;
use App\Models\Product;
use App\Models\Service;
use App\Services\Knowledge\KnowledgePageMappingService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only mapping report for Sales AI product discovery.
 *
 * For every active CRM product: its ID, linked CRM services, website service
 * type ID, the service family discovery would use, canonical website URL
 * candidates (from n8n knowledge files and imported knowledge) and Meta
 * catalog retailer ID candidates (from the local catalog reference). Every
 * candidate is a suggestion for a person to confirm: nothing is written,
 * mapped or approved here.
 *
 * knowledge-pages.* groups the pending service/product facts by source page,
 * so one confirmed page (/admin/ai-knowledge/pages) covers all its items.
 */
class WhatsAppProductMappingReport extends Command
{
    protected $signature = 'ai:product-mapping-report
        {--knowledge-dir= : Folder of n8n wa-knowledge-*.json files to read canonical URLs from}
        {--out= : Output folder (default storage/app/mapping-report/<timestamp>)}';

    protected $description = 'Report CRM product mapping gaps for Sales AI discovery (read-only).';

    /** Names that read like lead statuses or add-ons: flagged for a decision, never excluded. */
    private const PLACEHOLDER = '/^(?:call not connected|empty|incoming lead|no requirement|hotel|cab service)$/i';

    /**
     * Proposals for products the router does not classify. Each needs the
     * business owner's decision; nothing here is applied anywhere.
     */
    private const FAMILY_PROPOSALS = [
        'do dham yatra by helicopter' => ['pilgrimage', 'Same pilgrimage family as Chardham.'],
        'helicopter tour mumbai' => ['helicopter_joyride', 'Decision: the router deliberately treats "helicopter tour" as different from a joyride. Joyride, or a new helicopter_tour family?'],
        'helicopter tour bangalore' => ['helicopter_joyride', 'Decision: as for Helicopter Tour Mumbai.'],
        'gangtok to bagdogra / bagdogra to gangtok helicopter' => ['private_helicopter_charter', 'Decision: a scheduled helicopter transfer; charter, or a new helicopter_transfer family?'],
        'private plane joyride ahmedabad' => ['plane_joyride', '"plane joyride" is not a router keyword today.'],
        'private plane tour hyderabad ( nagarjuna sagar)' => ['plane_joyride', 'Decision: a sightseeing plane tour; joyride family?'],
        'private plane tour surat' => ['plane_joyride', 'Decision: as for Hyderabad.'],
        'mumbai shirdi mumbai' => ['pilgrimage', 'Decision: Shirdi darshan by plane; pilgrimage or private_aircraft_charter?'],
        'commercial plane ambulance' => ['air_ambulance', 'Decision: medical transfer on a commercial flight; same urgent handling as air ambulance?'],
        'ground ambulance' => [null, 'Decision: not an air service; new medical_transfer family or handled by a person only?'],
        'train ambulance' => [null, 'Decision: as for Ground Ambulance.'],
        'flower shower' => [null, 'Decision: event service; new family or offered only when named?'],
        'hotel' => [null, 'Decision: add-on to a booking or a sellable product? Not excluded.'],
        'cab service' => [null, 'Decision: add-on to a booking or a sellable product? Not excluded.'],
        'call not connected' => [null, 'Looks like a lead status; confirm it is not sold.'],
        'empty' => [null, 'Looks like a placeholder; confirm it is not sold.'],
        'incoming lead' => [null, 'Looks like a lead status; confirm it is not sold.'],
        'no requirement' => [null, 'Looks like a lead status; confirm it is not sold.'],
    ];

    public function handle(): int
    {
        $pages = $this->knowledgePages();
        $catalog = Schema::hasTable('meta_catalog_products') ? MetaCatalogProduct::query()->get()->toBase() : collect();
        $services = Service::query()->get(['id', 'service', 'product_ids', 'status']);
        $rows = [];

        foreach (Product::query()->where('status', 1)->orderBy('product')->get() as $product) {
            $id = (string) $product->id;
            $name = (string) $product->product;
            $familyResolution = app(\App\Services\WhatsApp\ProductServiceFamilyService::class)->resolve($product);
            $family = $familyResolution['family'];
            $linked = $services->filter(fn (Service $service) => in_array($id, (array) $service->product_ids, true));
            $urls = $this->urlCandidates($name, $linked, $pages);
            $retailers = $this->retailerCandidates($product, $linked, $catalog);

            $issues = [];

            if (preg_match(self::PLACEHOLDER, trim($name)) === 1) {
                $issues[] = 'confirm whether it is sellable (not excluded)';
            }

            if ($product->website_service_type_id === null) {
                $issues[] = 'no website_service_type_id (website prices and pages cannot be linked)';
            }

            if ($family === null) {
                $issues[] = 'service family not recognised (discovery cannot offer it without a product name)';
            }

            if ($urls === []) {
                $issues[] = 'no canonical URL candidate';
            } elseif (count($urls) > 1 && $urls[0]['score'] === $urls[1]['score']) {
                $issues[] = 'ambiguous URL candidates';
            }

            if ($catalog->isEmpty()) {
                $issues[] = 'Meta catalog not synced locally (retailer candidates unknown)';
            } elseif ($retailers === []) {
                $issues[] = 'no Meta retailer candidate';
            }

            $proposal = self::FAMILY_PROPOSALS[mb_strtolower(trim(preg_replace('/\s+/', ' ', $name)))] ?? null;

            $rows[] = [
                'crm_product_id' => $id,
                'product' => $name,
                'website_service_type_id' => $product->website_service_type_id,
                'service_family' => $family,
                'service_family_source' => $familyResolution['source'],
                'proposed_family' => $family === null ? ($proposal[0] ?? null) : null,
                'proposal_note' => $family === null ? ($proposal[1] ?? 'Decision: which family, if any?') : null,
                'crm_services' => $linked->map(fn (Service $service) => $service->service.' ['.$service->id.']'.((int) $service->status === 1 ? '' : ' (inactive)'))->values()->all(),
                'url_candidates' => $urls,
                'retailer_candidates' => $retailers,
                'issues' => $issues,
                'status' => $issues === [] ? 'ready' : (preg_match(self::PLACEHOLDER, trim($name)) === 1 ? 'confirm_sellable' : 'needs_mapping'),
            ];
        }

        $dir = (string) ($this->option('out') ?: storage_path('app/mapping-report/'.now()->format('Ymd-His')));

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($dir.'/report.json', json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        file_put_contents($dir.'/report.md', $this->markdown($rows, $pages->count(), $catalog->count()));
        $this->writeCsv($dir.'/report.csv', $rows);

        $pageRows = Schema::hasTable('ai_knowledge_items') && Schema::hasColumn('ai_knowledge_items', 'mapping_status')
            ? app(KnowledgePageMappingService::class)->pendingPages()
            : [];
        file_put_contents($dir.'/knowledge-pages.json', json_encode($pageRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        file_put_contents($dir.'/knowledge-pages.md', $this->pagesMarkdown($pageRows));
        $this->writePagesCsv($dir.'/knowledge-pages.csv', $pageRows);

        $this->table(['Product', 'Family', 'Type ID', 'Status', 'Best URL'], array_map(fn ($row) => [
            mb_substr($row['product'], 0, 40),
            $row['service_family'] ?? '-',
            $row['website_service_type_id'] ?? '-',
            $row['status'],
            $row['url_candidates'][0]['url'] ?? '-',
        ], $rows));
        $this->info('Report: '.$dir);
        $this->info(json_encode(['pending_pages' => count($pageRows), 'pending_items' => array_sum(array_column($pageRows, 'pending_items'))] + $this->pageTotals($pageRows)));

        return self::SUCCESS;
    }

    /** @return array<string, array{pages: int, items: int}> */
    private function pageTotals(array $rows): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $totals[$row['status']]['pages'] = ($totals[$row['status']]['pages'] ?? 0) + 1;
            $totals[$row['status']]['items'] = ($totals[$row['status']]['items'] ?? 0) + $row['pending_items'];
        }

        return $totals;
    }

    private function writePagesCsv(string $path, array $rows): void
    {
        $out = fopen($path, 'w');
        fputcsv($out, ['url', 'status', 'pending_items', 'ready_items', 'policy_review_items', 'cities', 'services', 'sample_titles', 'notes', 'suggestions', 'owner_decision']);

        foreach ($rows as $row) {
            fputcsv($out, [
                $row['url'], $row['status'], $row['pending_items'], $row['ready_items'], $row['policy_review_items'],
                implode('; ', $row['cities']), implode('; ', $row['services']), implode('; ', $row['sample_titles']), implode('; ', $row['notes']),
                implode('; ', array_map(fn ($s) => $s['product'].' ('.$s['basis'].')', $row['suggestions'])),
                '',
            ]);
        }

        fclose($out);
    }

    private function pagesMarkdown(array $rows): string
    {
        $cell = fn (string $text) => str_replace(['|', "\n"], ['/', ' '], $text);
        $md = [
            '# Pending Drive knowledge by source page (read-only)',
            '',
            'Suggestions only: nothing has been mapped or approved. Confirm a page on /admin/ai-knowledge/pages: one decision maps all its items, without a deployment.',
            '',
            '| Status | Pages | Items |',
            '|---|---|---|',
        ];

        foreach ($this->pageTotals($rows) as $status => $total) {
            $md[] = '| '.$status.' | '.$total['pages'].' | '.$total['items'].' |';
        }

        foreach (array_unique(array_column($rows, 'status')) as $status) {
            array_push($md, '', '## '.$status, '', '| Page | Items | Cities | Services | Suggested CRM product | Notes |', '|---|---|---|---|---|---|');

            foreach ($rows as $row) {
                if ($row['status'] === $status) {
                    $md[] = '| '.implode(' | ', array_map($cell, [
                        $row['url'], (string) $row['pending_items'], implode(', ', $row['cities']), implode(', ', $row['services']),
                        implode('; ', array_map(fn ($s) => $s['product'].' ('.$s['basis'].')', $row['suggestions'])) ?: '-',
                        implode(', ', $row['notes']),
                    ])).' |';
                }
            }
        }

        return implode("\n", $md)."\n";
    }

    /**
     * Canonical pages known locally: n8n knowledge files and imported Drive
     * knowledge sources (read-only).
     */
    private function knowledgePages(): Collection
    {
        $pages = collect();
        $dir = (string) $this->option('knowledge-dir');

        if ($dir !== '' && is_dir($dir)) {
            foreach (glob(rtrim($dir, '/\\').'/wa-knowledge-*.json') ?: [] as $file) {
                $json = json_decode((string) file_get_contents($file), true);

                if (is_array($json) && !empty($json['source_url'])) {
                    $pages->push(['url' => (string) $json['source_url'], 'title' => (string) ($json['source_title'] ?? '')]);
                }
            }
        }

        if (Schema::hasTable('ai_knowledge_sources') && Schema::hasColumn('ai_knowledge_sources', 'source_url')) {
            foreach (DB::table('ai_knowledge_sources')->whereNotNull('source_url')->get(['source_url', 'name as title']) as $source) {
                $pages->push(['url' => (string) $source->source_url, 'title' => (string) ($source->title ?? '')]);
            }
        }

        // A site root or a contact/about page says nothing about which product a page belongs to.
        return $pages->unique('url')
            ->filter(fn (array $page) => preg_match('#^/?(?:(?:index|contact|contact-us|about|about-us|faq|blog|terms|privacy|careers)(?:\.php)?)?/?$#i', (string) parse_url($page['url'], PHP_URL_PATH)) !== 1)
            ->values();
    }

    /** @return array<int, array{url: string, title: string, score: float}> */
    private function urlCandidates(string $name, Collection $services, Collection $pages): array
    {
        $wanted = KnowledgePageMappingService::tokens($name);

        if ($wanted === []) {
            return [];
        }

        $scored = $pages->map(function (array $page) use ($wanted) {
            // URL path only: page titles carry site-wide service lists.
            $have = KnowledgePageMappingService::tokens((string) parse_url($page['url'], PHP_URL_PATH));
            $common = array_intersect($wanted, $have);
            $distinctive = array_diff($wanted, KnowledgePageMappingService::GENERIC_WORDS) === [] || array_diff($common, KnowledgePageMappingService::GENERIC_WORDS) !== [];

            return $page + ['score' => $distinctive ? round(count($common) / count($wanted), 2) : 0.0];
        })->filter(fn ($page) => $page['score'] >= 0.5)
            ->sortByDesc(fn ($page) => [$page['score'], -mb_strlen($page['url'])])
            ->take(3)
            ->values()
            ->all();

        return $scored;
    }

    /** @return array<int, array{retailer_id: string, name: string, mapping_status: string, basis: string}> */
    private function retailerCandidates(Product $product, Collection $services, Collection $catalog): array
    {
        if ($catalog->isEmpty()) {
            return [];
        }

        $mapped = $catalog->filter(fn (MetaCatalogProduct $item) => (string) $item->product_id === (string) $product->id)
            ->map(fn (MetaCatalogProduct $item) => ['retailer_id' => (string) $item->retailer_id, 'name' => (string) $item->name, 'mapping_status' => (string) $item->mapping_status, 'basis' => 'mapped']);

        $byName = $catalog->filter(function (MetaCatalogProduct $item) use ($services, $product) {
            $itemTokens = KnowledgePageMappingService::tokens((string) $item->name.' '.$item->retailer_id);

            foreach ($services->pluck('service')->push((string) $product->product) as $label) {
                $wanted = KnowledgePageMappingService::tokens((string) $label);

                if ($wanted !== [] && count(array_intersect($wanted, $itemTokens)) / count($wanted) >= 0.67) {
                    return true;
                }
            }

            return false;
        })->map(fn (MetaCatalogProduct $item) => ['retailer_id' => (string) $item->retailer_id, 'name' => (string) $item->name, 'mapping_status' => (string) $item->mapping_status, 'basis' => 'name_match']);

        return $mapped->merge($byName)->unique('retailer_id')->take(10)->values()->all();
    }

    private function writeCsv(string $path, array $rows): void
    {
        $out = fopen($path, 'w');
        fputcsv($out, ['crm_product_id', 'product', 'status', 'website_service_type_id', 'service_family', 'proposed_family', 'proposal_note', 'crm_services', 'url_candidates', 'meta_retailer_candidates', 'issues']);

        foreach ($rows as $row) {
            fputcsv($out, [
                $row['crm_product_id'], $row['product'], $row['status'], $row['website_service_type_id'], $row['service_family'], $row['proposed_family'], $row['proposal_note'],
                implode('; ', $row['crm_services']),
                implode('; ', array_map(fn ($c) => $c['url'].' ('.$c['score'].')', $row['url_candidates'])),
                implode('; ', array_map(fn ($c) => $c['retailer_id'].' ('.$c['basis'].')', $row['retailer_candidates'])),
                implode('; ', $row['issues']),
            ]);
        }

        fclose($out);
    }

    private function markdown(array $rows, int $pageCount, int $catalogCount): string
    {
        $md = [
            '# Sales AI product mapping report (read-only)',
            '',
            'Generated '.now()->toDateTimeString().' from the local CRM. Pages read: '.$pageCount.'. Meta catalog items in the local reference: '.$catalogCount.'.',
            'Every candidate below is a suggestion. Nothing has been mapped or approved; confirm each mapping before it is applied.',
            '',
            '| Product | CRM product ID | Website type ID | Family | Status |',
            '|---|---|---|---|---|',
        ];

        foreach ($rows as $row) {
            $md[] = '| '.$row['product'].' | `'.$row['crm_product_id'].'` | '.($row['website_service_type_id'] ?? '–').' | '.($row['service_family'] ?? '–').' | '.$row['status'].' |';
        }

        foreach ($rows as $row) {
            if ($row['status'] === 'ready') {
                continue;
            }

            $md[] = '';
            $md[] = '## '.$row['product'];
            $md[] = '- CRM product ID: `'.$row['crm_product_id'].'`';
            $md[] = '- Website service type ID: '.($row['website_service_type_id'] ?? 'not set');
            $md[] = '- Discovery service family: '.($row['service_family'] ?? 'not recognised');
            if ($row['service_family'] === null) {
                $md[] = '- Proposed family (needs your decision): '.($row['proposed_family'] ?? 'none').'. '.$row['proposal_note'];
            }
            $md[] = '- CRM services: '.($row['crm_services'] === [] ? 'none' : implode('; ', $row['crm_services']));
            $md[] = '- Canonical URL candidates: '.($row['url_candidates'] === [] ? 'none' : implode('; ', array_map(fn ($c) => $c['url'].' ('.$c['score'].')', $row['url_candidates'])));
            $md[] = '- Meta retailer candidates: '.($row['retailer_candidates'] === [] ? 'none / not synced' : implode('; ', array_map(fn ($c) => $c['retailer_id'].' ('.$c['basis'].')', $row['retailer_candidates'])));
            $md[] = '- To resolve: '.implode('; ', $row['issues']);
        }

        return implode("\n", $md)."\n";
    }
}
