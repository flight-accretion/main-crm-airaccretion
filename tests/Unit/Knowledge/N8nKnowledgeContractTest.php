<?php

namespace Tests\Unit\Knowledge;

use App\Services\Knowledge\N8nKnowledgeDocumentParser;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Contract test against real n8n collector output (public website text only,
 * copied unchanged from crm_knowledge_base): one complete and one partial
 * knowledge file and one review file. Any change to the collector's JSON
 * contract fails here before it can reach production.
 */
class N8nKnowledgeContractTest extends TestCase
{
    private function fixture(string $prefix): array
    {
        $files = glob(base_path('tests/Fixtures/n8n-knowledge/'.$prefix.'-*.json'));
        sort($files);

        return array_map(fn ($path) => [basename($path), file_get_contents($path)], $files);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_real_knowledge_files_parse_with_verified_hashes_and_evidence(): void
    {
        $parser = new N8nKnowledgeDocumentParser();
        $statuses = [];

        foreach ($this->fixture('wa-knowledge') as [$name, $body]) {
            $result = $parser->parse($name, $body);
            $raw = json_decode($body, true);

            $this->assertTrue($result['valid'], $name.': '.implode(',', $result['errors']));
            $this->assertSame('knowledge', $result['kind']);
            $this->assertSame([], $result['rejected_items'], $name.' items must all pass CRM verification.');
            $this->assertCount(count($raw['items']), $result['items']);
            $this->assertSame(hash('sha256', $raw['source_text']), $result['document']['source_content_hash']);
            $this->assertSame('n8n_website:'.substr($name, 13, 64), $result['document']['source_key']);
            $statuses[] = $result['document']['extraction_status'];

            foreach ($result['items'] as $item) {
                $this->assertFalse($item['metadata']['commercial_authority']);
                $this->assertContains($item['knowledge_type'], N8nKnowledgeDocumentParser::KNOWLEDGE_TYPES);
            }
        }

        sort($statuses);
        $this->assertSame(['complete', 'partial'], $statuses);
    }

    public function test_real_review_file_is_classified_as_review(): void
    {
        [[$name, $body]] = $this->fixture('wa-review');

        $result = (new N8nKnowledgeDocumentParser())->parse($name, $body);

        $this->assertTrue($result['valid'], implode(',', $result['errors']));
        $this->assertSame(['review', 'review'], [$result['kind'], $result['document']['extraction_status']]);
    }

    public function test_tampering_with_a_real_file_is_detected(): void
    {
        [$name, $body] = $this->fixture('wa-knowledge')[0];
        $parser = new N8nKnowledgeDocumentParser();

        $document = json_decode($body, true);
        $document['items'][0]['content'] .= ' Free upgrade for every guest.';
        $this->assertSame(['content_hash_mismatch' => 1], $parser->parse($name, json_encode($document))['rejected_items']);

        $document = json_decode($body, true);
        $document['source_text'] = str_replace('a', 'o', $document['source_text']);
        $this->assertSame(['source_hash_mismatch'], $parser->parse($name, json_encode($document))['errors']);

        $this->assertSame(['source_key_mismatch'], $parser->parse('wa-knowledge-'.str_repeat('0', 64).'.json', $body)['errors']);
        $this->assertSame(['kind_content_mismatch'], $parser->parse('wa-review-'.substr($name, 13, 64).'.json', $body)['errors']);

        $document = json_decode($body, true);
        $document['schema_version'] = 2;
        $this->assertSame(['unsupported_schema_version'], $parser->parse($name, json_encode($document))['errors']);
    }
}
