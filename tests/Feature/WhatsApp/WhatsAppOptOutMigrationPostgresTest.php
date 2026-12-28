<?php

namespace Tests\Feature\WhatsApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Opt-out migration up / re-run / down on real PostgreSQL in a disposable
 * schema of the isolated QA database; existing contact rows keep their data.
 */
class WhatsAppOptOutMigrationPostgresTest extends IsolatedWave2PostgresTestCase
{
    public function test_opt_out_migration_is_additive_and_reversible_on_postgresql(): void
    {
        $original = DB::getDefaultConnection();
        $schema = 'wa_opt_mig_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        config(['database.connections.wa_opt_mig' => config('database.connections.pgsql')]);
        $db = DB::connection('wa_opt_mig');
        $identity = $db->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);
        $db->statement('CREATE SCHEMA '.$schema);

        try {
            $db->statement('CREATE TABLE '.$schema.'.whatsapp_contacts (LIKE public.whatsapp_contacts INCLUDING ALL)');
            config(['database.connections.wa_opt_mig.schema' => $schema]);
            DB::purge('wa_opt_mig');
            $db = DB::connection('wa_opt_mig');
            $this->assertSame($schema, $db->selectOne('select current_schema() as schema')->schema);
            DB::setDefaultConnection('wa_opt_mig');

            $db->statement('ALTER TABLE whatsapp_contacts DROP COLUMN IF EXISTS marketing_opted_out_at');
            $db->statement('ALTER TABLE whatsapp_contacts DROP COLUMN IF EXISTS marketing_opt_out_source');
            $contactId = (string) Str::uuid();
            $db->table('whatsapp_contacts')->insert(['id' => $contactId, 'name' => 'Synthetic', 'normalized_phone' => '7000000001', 'raw_phone' => '+91 7000000001', 'created_at' => now(), 'updated_at' => now()]);
            $before = (array) $db->table('whatsapp_contacts')->where('id', $contactId)->first();

            require_once database_path('migrations/2026_12_28_110000_add_marketing_opt_out_to_whatsapp_contacts.php');
            $migration = new \AddMarketingOptOutToWhatsappContacts();
            $migration->up();
            $migration->up(); // guarded re-run is a no-op

            $this->assertTrue(Schema::hasColumn('whatsapp_contacts', 'marketing_opted_out_at'));
            $this->assertTrue(Schema::hasTable('whatsapp_consent_events'));
            $after = (array) $db->table('whatsapp_contacts')->where('id', $contactId)->first();
            $this->assertNull($after['marketing_opted_out_at']);
            $this->assertSame($before, array_intersect_key($after, $before), 'Existing contact data is unchanged.');

            $migration->down();
            $this->assertFalse(Schema::hasColumn('whatsapp_contacts', 'marketing_opted_out_at'));
            $this->assertFalse(Schema::hasTable('whatsapp_consent_events'));
            $this->assertSame(1, $db->table('whatsapp_contacts')->count());
        } finally {
            DB::setDefaultConnection($original);

            if (!preg_match('/^wa_opt_mig_qa_[a-f0-9]{12}$/', $schema)) {
                throw new \RuntimeException('Unsafe cleanup.');
            }

            $db->statement('DROP SCHEMA IF EXISTS '.$schema.' CASCADE');
            DB::purge('wa_opt_mig');
        }
    }
}
