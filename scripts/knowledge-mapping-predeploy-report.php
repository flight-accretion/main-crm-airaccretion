<?php

/*
 * Read-only report of pending Drive knowledge by source page, for a CRM that
 * does not have the page-mapping release yet. It uses only tables, config and
 * classes of the deployed release, inside a READ ONLY transaction, and prints
 * to standard output. No file is written in the container.
 *
 *   docker compose -f docker-compose.prod.yml exec -T <app service> php < scripts/knowledge-mapping-predeploy-report.php > report.md
 *   ... exec -T -e REPORT_FORMAT=csv <app service> php < ... > report.csv
 */

if (!function_exists('app') || !app()->bound('db')) {
    $root = getenv('CRM_ROOT') ?: getcwd();
    require $root.'/vendor/autoload.php';
    $laravel = require $root.'/bootstrap/app.php';
    $laravel->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

(function () {
    $db = Illuminate\Support\Facades\DB::connection();
    $url = fn ($value) => App\Services\Knowledge\WebsiteUrl::canonical($value);
    $json = fn ($value) => (array) json_decode((string) $value, true);
    $place = fn ($value) => str_replace('bengaluru', 'bangalore', mb_strtolower(trim((string) $value)));
    $same = fn ($a, $b) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($a, '/').'(?![\p{L}\p{N}])/u', $b) === 1
        || preg_match('/(?<![\p{L}\p{N}])'.preg_quote($b, '/').'(?![\p{L}\p{N}])/u', $a) === 1;
    $db->beginTransaction();

    try {
        if ($db->getDriverName() === 'pgsql') {
            $db->statement('SET TRANSACTION READ ONLY');
        }

        $names = $db->table('products')->where('status', 1)->pluck('product', 'id')->all();
        $catalogId = trim((string) config('meta_catalog.catalog_id'));
        $catalog = [];

        foreach ($db->table('meta_catalog_products')->whereNotNull('url')
            ->when($catalogId !== '', fn ($query) => $query->where('catalog_id', $catalogId))
            ->get(['url', 'product_id', 'mapping_status', 'mapping_notes', 'is_present']) as $row) {
            $catalog[(string) $url($row->url)][] = $row;
        }

        $pages = [];

        foreach ($db->table('ai_knowledge_items as i')->join('ai_knowledge_sources as s', 's.id', '=', 'i.source_id')
            ->where('s.provider', 'google_drive')->where('s.document_kind', 'knowledge')
            ->whereIn('i.knowledge_type', ['service', 'product'])
            ->whereIn('i.approval_status', ['pending_mapping', 'pending_review'])
            ->whereNotIn('i.mapping_status', ['mapped', 'global'])
            ->orderBy('i.source_url')->orderBy('i.id')
            ->get(['i.source_url', 'i.title', 'i.city', 'i.approval_status', 'i.metadata']) as $item) {
            $page = $url($item->source_url) ?? (string) $item->source_url;
            $rows = $catalog[$page] ?? [];
            $present = array_filter($rows, fn ($row) => (bool) $row->is_present);
            $rows = $present ?: $rows;
            $mapped = array_filter($rows, fn ($row) => $row->mapping_status === 'mapped' && isset($names[$row->product_id]));
            $ids = array_unique(array_map(fn ($row) => $row->product_id, $mapped));
            $cities = [];

            foreach ($mapped as $row) {
                foreach ($json($row->mapping_notes) as $note) {
                    is_string($note) && str_starts_with($note, 'city:') && $cities[] = $place(substr($note, 5));
                }
            }

            $metadata = $json($item->metadata);
            $supplied = array_filter((array) ($metadata['mapping_notes'] ?? []), fn ($note) => is_string($note) && str_starts_with($note, 'identifier_'));
            $city = $place($item->city);
            $result = match (true) {
                $supplied !== [] => 'needs_drive_document',
                count($ids) > 1 || array_filter($rows, fn ($row) => in_array($row->mapping_status, ['conflict', 'ambiguous'], true)) !== [] => 'conflict_or_ambiguous',
                $ids === [] => 'needs_owner_decision',
                $city !== '' && $cities !== [] && array_filter($cities, fn ($known) => $same($known, $city)) === [] => 'city_conflict',
                default => 'exact_catalog_match',
            };
            $entry = $pages[$page] ?? ['items' => 0, 'policy' => 0, 'results' => [], 'cities' => [], 'services' => [], 'titles' => [], 'verified' => []];
            $entry['items']++;
            $entry['policy'] += $item->approval_status === 'pending_review' ? 1 : 0;
            $entry['results'][$result] = ($entry['results'][$result] ?? 0) + 1;
            $city !== '' && $entry['cities'][$city] = true;
            !empty($metadata['service_name']) && is_string($metadata['service_name']) && $entry['services'][$metadata['service_name']] = true;
            count($entry['titles']) < 3 && $entry['titles'][] = $item->title;
            count($ids) === 1 && $entry['verified'] = [$names[reset($ids)]];
            $pages[$page] = $entry;
        }

        $words = fn ($text) => array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [], fn ($word) => mb_strlen($word) >= 3
            && !in_array($word, ['php', 'the', 'and', 'for', 'helicopter', 'plane', 'ride', 'joyride', 'joy', 'tour', 'private', 'yacht', 'charter', 'sightseeing', 'india', 'package', 'yatra', 'ambulance', 'boat', 'sail', 'motor'], true)));

        $rows = [];
        $totals = [];

        foreach ($pages as $page => $entry) {
            $segments = array_values(array_filter(explode('/', (string) parse_url($page, PHP_URL_PATH))));
            $strip = fn ($segment) => preg_replace('/\.php$/i', '', (string) $segment);
            $rule = config('meta_catalog.retailer_overrides.'.$strip(end($segments))) ?: config('meta_catalog.url_folder_map.'.$strip($segments[0] ?? ''));
            $suggestions = [];

            if ($entry['verified'] === []) {
                is_array($rule) && in_array($rule['product'] ?? null, $names, true) && $suggestions[] = $rule['product'].' [approved folder: '.implode(', ', (array) ($rule['cities'] ?? [])).']';

                foreach ($names as $name) {
                    if (count($suggestions) < 3 && ($rule['product'] ?? null) !== $name && array_intersect($words($name), $words(implode(' ', $segments))) !== []) {
                        $suggestions[] = $name.' [address words]';
                    }
                }
            }

            foreach ($entry['results'] as $result => $count) {
                $totals[$result] = [($totals[$result][0] ?? 0) + 1, ($totals[$result][1] ?? 0) + $count];
            }

            ksort($entry['results']);
            $rows[] = [
                $page, $entry['items'], http_build_query($entry['results'], '', '; '), $entry['policy'], implode(', ', array_keys($entry['cities'])),
                implode(', ', array_slice(array_keys($entry['services']), 0, 6)), implode('; ', $entry['titles']),
                implode(', ', $entry['verified']), implode('; ', $suggestions),
            ];
        }
    } finally {
        $db->rollBack();
    }

    usort($rows, fn ($a, $b) => [$b[1], $a[0]] <=> [$a[1], $b[0]]);
    $header = ['page', 'pending_items', 'result', 'policy_review_items', 'cities_stated', 'services', 'sample_titles', 'verified_crm_product', 'suggestions'];
    $out = fopen('php://output', 'w');

    if (getenv('REPORT_FORMAT') === 'csv') {
        // Text that a spreadsheet would run as a formula is kept as text.
        $safe = fn ($value) => is_string($value) && preg_match('/^[=+\-@]/', $value) === 1 ? "'".$value : $value;
        fputcsv($out, $header);
        array_walk($rows, fn ($row) => fputcsv($out, array_map($safe, $row)));

        return;
    }

    fwrite($out, "# Pending Drive knowledge by source page (read-only, before deployment)\n\nSuggestions only. City is checked; the service check runs at reprocessing.\n\n| Result | Pages | Items |\n|---|---|---|\n");
    array_walk($totals, fn ($total, $result) => fwrite($out, "| $result | $total[0] | $total[1] |\n"));
    fwrite($out, '| total | '.count($rows).' | '.array_sum(array_column($rows, 1))." |\n\n| ".implode(' | ', $header)." |\n|".str_repeat('---|', count($header))."\n");
    array_walk($rows, fn ($row) => fwrite($out, '| '.implode(' | ', array_map(fn ($cell) => str_replace(['|', "\n"], ['/', ' '], (string) $cell), $row))." |\n"));
})();
