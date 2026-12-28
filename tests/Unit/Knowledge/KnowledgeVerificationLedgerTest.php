<?php

namespace Tests\Unit\Knowledge;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeSource;
use App\Services\Knowledge\DriveKnowledgeSyncService;
use App\Services\Knowledge\KnowledgeRetrievalService;
use Illuminate\Support\Carbon;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * Durable per-source freshness ledger (wa-verify-<page hash>.json): the
 * collector proves it re-fetched a page and found the same text. Only an
 * exact match on source_key, Drive file and page hash refreshes freshness;
 * price-bearing knowledge must still be within the 15-day target.
 */
class KnowledgeVerificationLedgerTest extends KnowledgeSqliteTestCase
{
    private const GOA_URL = 'https://accretionaviation.com/yacht-in-goa';

    private const GOA_TEXT = "Yacht in Goa\nSail from Panjim jetty on a private yacht. Sunset cruise lasts two hours.\n"
        ."Bay Star yacht hosts up to 20 guests on deck.\nSunset cruise from Rs 12,000 per hour.";

    private string $fileId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->putDocument($this->knowledgeDocument(self::GOA_URL, self::GOA_TEXT, [
            $this->knowledgeItem('goa-service', 'service', 'Yacht in Goa',
                'Private yacht cruises in Goa sail from Panjim jetty; the sunset cruise lasts two hours.',
                ['Sail from Panjim jetty on a private yacht.', 'Sunset cruise lasts two hours.'], ['city' => 'Goa']),
            $this->knowledgeItem('goa-price', 'service', 'Goa sunset cruise price',
                'The Goa sunset cruise starts from Rs 12,000 per hour.',
                ['Sunset cruise from Rs 12,000 per hour.'], ['city' => 'Goa']),
        ]));
        $this->sync();
        $this->fileId = AiKnowledgeSource::query()->where('document_kind', 'knowledge')->sole()->external_file_id;
    }

    public function test_matching_ledger_entry_refreshes_freshness_once(): void
    {
        $this->putDocument($this->ledger(self::GOA_TEXT, '2026-08-23T08:30:00.000Z'));

        $result = $this->sync();

        $this->assertSame(1, $result['counts']['run_report_entries_applied']);
        $this->assertSame('2026-08-23 08:30:00', $this->item('goa-service')->verified_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-23 08:30:00', AiKnowledgeSource::query()->where('document_kind', 'knowledge')->sole()->collector_verified_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('n8n_verification', AiKnowledgeSource::query()->where('source_key', 'like', 'n8n_verify:%')->sole()->source_type);
        $this->assertSame(0, $this->sync()['counts']['run_report_entries_applied'], 'An unchanged ledger file is not processed again.');
    }

    public function test_an_older_ledger_entry_never_moves_freshness_backwards(): void
    {
        $this->putDocument($this->ledger(self::GOA_TEXT, '2026-08-23T08:30:00.000Z'));
        $this->sync();
        $this->putDocument($this->ledger(self::GOA_TEXT, '2026-08-21T08:30:00.000Z'));
        $this->sync();

        $this->assertSame('2026-08-23 08:30:00', $this->item('goa-service')->verified_at->utc()->format('Y-m-d H:i:s'));
    }

    /** @dataProvider invalidLedgers */
    public function test_invalid_or_mismatched_ledger_entries_are_ignored(callable $mutate, string $expected): void
    {
        [$name, $body] = $this->ledger(self::GOA_TEXT, '2026-08-23T08:30:00.000Z');
        [$name, $document] = $mutate($name, json_decode($body, true), $this);
        $this->putDocument([$name, json_encode($document, JSON_UNESCAPED_SLASHES)]);

        $result = $this->sync();

        $this->assertSame(0, $result['counts']['run_report_entries_applied']);
        $this->assertSame('2026-08-20', $this->item('goa-service')->verified_at->utc()->toDateString());
        if ($expected !== 'ignored') {
            $this->assertContains($expected, $result['diagnostics']['invalid_files'][$name] ?? []);
        }
    }

    public function invalidLedgers(): array
    {
        $otherHash = hash('sha256', 'different page text');

        return [
            'file name hash differs from content hash' => [fn ($name, $doc) => ['wa-verify-'.$otherHash.'.json', $doc], 'hash_mismatch'],
            'verified in the future' => [fn ($name, $doc) => [$name, array_merge($doc, ['verified_at' => '2026-08-24T12:00:00.000Z'])], 'invalid_verified_at'],
            'fetch failed' => [fn ($name, $doc) => [$name, array_merge($doc, ['status' => 'fetch_failed'])], 'unverified_status'],
            'malformed source key' => [fn ($name, $doc) => [$name, array_merge($doc, ['source_key' => 'website:goa'])], 'invalid_source_key'],
            'another page source key' => [fn ($name, $doc, $test) => [$name, array_merge($doc, ['source_key' => 'n8n_website:'.hash('sha256', 'page:https://accretionaviation.com/other')])], 'ignored'],
            'another Drive file' => [fn ($name, $doc) => [$name, array_merge($doc, ['drive_file_id' => 'drv_another_file_0000000'])], 'ignored'],
            'different page text' => [fn ($name, $doc) => ['wa-verify-'.$otherHash.'.json', array_merge($doc, ['source_content_hash' => $otherHash])], 'ignored'],
        ];
    }

    public function test_price_bearing_knowledge_must_be_within_the_target_freshness(): void
    {
        config()->set('ai_knowledge.retrieval.enabled', true);
        $this->assertTrue((bool) data_get($this->item('goa-price')->metadata, 'validation.contains_price_reference'));
        $this->assertFalse((bool) data_get($this->item('goa-service')->metadata, 'validation.contains_price_reference'));

        $text = fn () => (string) app(KnowledgeRetrievalService::class)->retrieve(collect([$this->goaYacht]), ['city' => 'Goa', 'current_customer_message' => 'sunset cruise in goa price'])['text'];

        Carbon::setTestNow(Carbon::parse('2026-08-20 10:00:00', 'UTC')->addDays(14));
        $this->assertStringContainsString('Rs 12,000', $text());

        // Day 16: past the 15-day target, inside the 21-day tolerance.
        Carbon::setTestNow(Carbon::parse('2026-08-20 10:00:00', 'UTC')->addDays(16));
        $this->assertStringNotContainsString('Rs 12,000', $text(), 'Price-bearing knowledge never uses the 21-day tolerance.');
        $this->assertStringContainsString('Panjim jetty', $text(), 'Stable non-commercial knowledge may use the tolerance.');
    }

    // ------------------------------------------------------------------

    private function ledger(string $pageText, string $verifiedAt): array
    {
        $hash = hash('sha256', $pageText);

        return ['wa-verify-'.$hash.'.json', json_encode([
            'schema_version' => 1,
            'source_key' => 'n8n_website:'.$this->pageHash(self::GOA_URL),
            'source_content_hash' => $hash,
            'drive_file_id' => $this->fileId,
            'status' => 'unchanged',
            'verified_at' => $verifiedAt,
            'execution_id' => 'exec-1',
        ], JSON_UNESCAPED_SLASHES)];
    }

    private function sync(): array
    {
        return $this->app->make(DriveKnowledgeSyncService::class)->run(false);
    }

    private function item(string $label): AiKnowledgeItem
    {
        return AiKnowledgeItem::query()->where('item_key', $this->itemKey($label))->sole();
    }
}
