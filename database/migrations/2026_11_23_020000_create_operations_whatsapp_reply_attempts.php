<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('operations_whatsapp_reply_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->uuid('actor_id');
            $table->string('payload_sha256', 64);
            $table->json('result')->nullable();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('operations_whatsapp_reply_attempts')
            && DB::table('operations_whatsapp_reply_attempts')->exists()) {
            throw new RuntimeException('Reply attempts exist. Keep them to prevent duplicate sends.');
        }

        Schema::dropIfExists('operations_whatsapp_reply_attempts');
    }
};
