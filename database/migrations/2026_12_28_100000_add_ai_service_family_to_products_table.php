<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data-driven Sales AI service family per CRM product (approved 2026-12-26).
 *
 * Additive, nullable and reversible. NULL everywhere means "unchanged": the
 * family still comes from the product name, exactly as before. Nothing
 * existing is altered; no financial, vendor or assignment column is touched.
 */
class AddAiServiceFamilyToProductsTable extends Migration
{
    public function up()
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'ai_service_family')) {
                // One of App\Services\WhatsApp\ProductServiceFamilyService::FAMILIES.
                $table->string('ai_service_family', 60)->nullable();
            }

            if (!Schema::hasColumn('products', 'ai_discoverable')) {
                // false: never offered by service discovery; null: by family.
                $table->boolean('ai_discoverable')->nullable();
            }

            if (!Schema::hasColumn('products', 'ai_family_updated_by')) {
                $table->string('ai_family_updated_by', 100)->nullable();
            }

            if (!Schema::hasColumn('products', 'ai_family_updated_at')) {
                $table->timestamp('ai_family_updated_at')->nullable();
            }
        });
    }

    public function down()
    {
        Schema::table('products', function (Blueprint $table) {
            foreach (['ai_service_family', 'ai_discoverable', 'ai_family_updated_by', 'ai_family_updated_at'] as $column) {
                if (Schema::hasColumn('products', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
}
