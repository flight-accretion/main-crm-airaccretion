<?php

namespace Tests\Feature\Knowledge;

use App\Models\Product;
use App\Services\WhatsApp\ProductServiceFamilyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * The ai_service_family migration on PostgreSQL: up, use and down inside the
 * isolated QA transaction, which is rolled back afterwards, so the QA
 * database schema is never changed.
 */
class ProductServiceFamilyPostgresTest extends IsolatedWave2PostgresTestCase
{
    public function test_migration_up_family_resolution_and_down_on_postgres(): void
    {
        require_once database_path('migrations/2026_12_28_100000_add_ai_service_family_to_products_table.php');
        $migration = new \AddAiServiceFamilyToProductsTable();
        $columns = ['ai_service_family', 'ai_discoverable', 'ai_family_updated_by', 'ai_family_updated_at'];

        if (Schema::hasColumn('products', 'ai_service_family')) {
            $this->markTestSkipped('The QA database already has the column; nothing to prove here.');
        }

        $migration->up();
        $migration->up(); // idempotent

        foreach ($columns as $column) {
            $this->assertTrue(Schema::hasColumn('products', $column), $column);
        }

        $nullable = collect(DB::select("select column_name, is_nullable from information_schema.columns where table_schema = current_schema() and table_name = 'products' and column_name in ('ai_service_family','ai_discoverable','ai_family_updated_by','ai_family_updated_at')"))
            ->pluck('is_nullable', 'column_name')->unique()->values()->all();
        $this->assertSame(['YES'], $nullable, 'Every new column is nullable.');

        $product = Product::query()->create(['id' => (string) Str::uuid(), 'product' => 'PG Family Probe '.Str::random(6), 'status' => 1]);
        $families = new ProductServiceFamilyService(app(\App\Services\WhatsAppDeterministicRouterService::class));
        $this->assertSame('none', $families->resolve($product->fresh())['source']);

        $families->set($product->fresh(), 'pilgrimage', null, 'PG test');
        $this->assertSame(['family' => 'pilgrimage', 'source' => 'data'], $families->resolve($product->fresh()));

        $families->set($product->fresh(), null, false, 'PG test');
        $this->assertSame(['family' => null, 'source' => 'excluded'], $families->resolve($product->fresh()));

        $migration->down();

        foreach ($columns as $column) {
            $this->assertFalse(Schema::hasColumn('products', $column), $column);
        }
    }
}
