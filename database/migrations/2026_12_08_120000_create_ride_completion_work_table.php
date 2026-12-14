<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ride_completion_work', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id')->unique();
            $table->uuid('ride_id');
            $table->uuid('actor_id');
            $table->uuid('voucher_id')->nullable();
            $table->decimal('total_amount', 15, 2);
            $table->string('invoice_number')->nullable();
            $table->timestamp('invoice_done_at')->nullable();
            $table->timestamp('review_done_at')->nullable();
            $table->timestamp('vendor_done_at')->nullable();
            $table->timestamp('airpoints_attempted_at')->nullable();
            $table->json('airpoints_result')->nullable();
            $table->timestamp('airpoints_done_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedSmallInteger('recovery_attempts')->default(0);
            $table->timestamps();
            $table->index(['finished_at', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_completion_work');
    }
};
