<?php

namespace Tests\Unit\Knowledge;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * The Drive knowledge and Meta Catalog schedules exist only when their flags
 * are enabled (both off by default) and use the approved cadence.
 */
class KnowledgeScheduleTest extends TestCase
{
    private function events(): \Illuminate\Support\Collection
    {
        $this->app->forgetInstance(Schedule::class);

        return collect($this->app->make(Schedule::class)->events());
    }

    private function find(string $command)
    {
        return $this->events()->first(fn ($event) => str_contains((string) $event->command, $command));
    }

    public function test_new_jobs_are_not_scheduled_by_default(): void
    {
        $this->assertFalse((bool) config('ai_knowledge.drive.sync_enabled'));
        $this->assertFalse((bool) config('meta_catalog.sync_enabled'));
        $this->assertFalse((bool) config('meta_catalog.send_enabled'));
        $this->assertFalse((bool) config('ai_knowledge.retrieval.enabled'));
        $this->assertFalse((bool) config('ai_knowledge.drive.consumption_enabled'));
        $this->assertFalse((bool) config('meta_whatsapp.webhook_enabled'));
        $this->assertFalse((bool) config('meta_whatsapp.webhook_inbound_enabled'));
        $this->assertSame('', trim((string) config('whatcrm.ai_sales_prompt_version')));

        $this->assertNull($this->find('ai:sync-drive-knowledge'));
        $this->assertNull($this->find('meta:sync-catalog'));
    }

    public function test_enabled_jobs_use_the_approved_cadence_without_overlap(): void
    {
        config()->set('ai_knowledge.drive.sync_enabled', true);
        config()->set('ai_knowledge.drive.poll_minutes', 15);
        config()->set('meta_catalog.sync_enabled', true);
        config()->set('meta_catalog.sync_interval_minutes', 60);

        $drive = $this->find('ai:sync-drive-knowledge');
        $this->assertNotNull($drive);
        $this->assertSame('*/15 * * * *', $drive->expression);
        $this->assertTrue($drive->withoutOverlapping);

        $meta = $this->find('meta:sync-catalog');
        $this->assertNotNull($meta);
        $this->assertSame('7 */1 * * *', $meta->expression);
        $this->assertTrue($meta->withoutOverlapping);

        config()->set('meta_catalog.sync_interval_minutes', 180);
        $this->assertSame('7 */3 * * *', $this->find('meta:sync-catalog')->expression);
    }
}
