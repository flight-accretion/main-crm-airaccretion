<?php

namespace Tests\Feature\GoogleChat;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

/**
 * Default: in-memory SQLite.
 * Set GOOGLE_CHAT_PG_QA_ROOT to the isolated QA directory to run the same
 * tests on PostgreSQL in a disposable per-test schema (tests/Support/google_chat_pg_qa.php).
 */
abstract class GoogleChatTestCase extends TestCase
{
    protected ?string $pgSchema = null;

    protected static function usesPostgres(): bool
    {
        return (bool) getenv('GOOGLE_CHAT_PG_QA_ROOT');
    }

    public function createApplication()
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';
        if (static::usesPostgres()) {
            $qa = require __DIR__.'/../../Support/google_chat_pg_qa.php';
            $pg = $qa['credentials']();
            $this->pgSchema = 'gchat_qa_'.bin2hex(random_bytes(6));
            $schema = $this->pgSchema;
            $app->afterBootstrapping(LoadConfiguration::class, function ($app) use ($qa, $pg, $schema) {
                $qa['configure']($app, $pg, $schema);
            });
            \Tests\Support\TestEnvironmentGuard::protectIsolated($app);
        } else {
            $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
                $app['config']->set('database.default', 'chat_test');
                $app['config']->set('database.connections.chat_test', [
                    'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
                    'foreign_key_constraints' => true,
                ]);
                $app['config']->set('services.google_chat.enabled', false);
                $app['config']->set('cache.default', 'array');
                $app['config']->set('queue.default', 'sync');
                $app['config']->set('session.driver', 'array');
            });
            \Tests\Support\TestEnvironmentGuard::protectStandard($app);
        }
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->pgSchema) {
            $identity = DB::selectOne('SELECT current_database() AS db, current_user AS role');
            $this->assertSame('accretion_wave1_qa', $identity->db);
            $this->assertSame('accretion_wave1_qa_role', $identity->role);
            // Surface any hidden lock wait as a named error instead of a silent stall.
            DB::statement("SET lock_timeout = '30s'");
            DB::statement('CREATE SCHEMA "'.$this->pgSchema.'"');
            DB::statement('SET search_path TO "'.$this->pgSchema.'"');
        } else {
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        }
        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->string('name'); $t->string('email')->nullable();
            $t->uuid('user_type_id')->nullable(); $t->integer('status')->default(1); $t->timestamps();
        });
        Schema::create('user_types', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->string('user_type'); $t->timestamps();
        });
        Schema::create('sales_executive_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('manager_id');
            $t->uuid('sales_executive_id');
            $t->integer('status')->default(1);
            $t->timestamps();
        });
        Schema::create('leads', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->uuid('representative_user_id')->nullable();
            $t->uuid('client_id')->nullable(); $t->timestamps();
        });
        Schema::create('clients', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->string('name'); $t->timestamps();
        });
        require_once database_path('migrations/2026_09_28_110135_create_lead_chat_tables.php');
        require_once database_path('migrations/2026_09_28_162820_add_google_sync_to_lead_chat.php');
        (new \CreateLeadChatTables)->up();
        (new \AddGoogleSyncToLeadChat)->up();
    }

    protected function tearDown(): void
    {
        if ($this->pgSchema && $this->app) {
            DB::disconnect();
            DB::statement("SET lock_timeout = '30s'");
            DB::statement('DROP SCHEMA IF EXISTS "'.$this->pgSchema.'" CASCADE');
        }
        parent::tearDown();
    }

    protected function harden(): void
    {
        require_once database_path('migrations/2026_09_29_180000_harden_google_chat_bridge.php');
        (new \HardenGoogleChatBridge)->up();
    }
}
