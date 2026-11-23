<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateInvoiceVersionsTable extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('invoice_id');
            $table->unsignedInteger('version_number');

            $table->string('invoice_number', 50);
            $table->decimal('customer_amount', 15, 2);
            $table->string('pdf_path', 500);
            $table->string('pdf_sha256', 64);

            $table->uuid('generated_by')->nullable();
            $table->timestamp('generated_at');

            $table->timestamps();

            $table->unique([
                'invoice_id',
                'version_number',
            ]);

            $table->foreign('invoice_id')
                ->references('id')
                ->on('invoices')
                ->restrictOnDelete();

            $table->foreign('generated_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('invoice_versions') && DB::table('invoice_versions')->exists()) {
            throw new RuntimeException('Invoice versions exist. Preserve history and use forward recovery.');
        }

        Schema::dropIfExists('invoice_versions');
    }
}
