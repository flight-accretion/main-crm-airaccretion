<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('queue_health_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->string('connection', 100);
            $table->string('queue', 100);

            $table->unsignedBigInteger('pending_count')
                ->default(0);

            $table->unsignedBigInteger('processing_count')
                ->default(0);

            $table->unsignedBigInteger('delayed_count')
                ->default(0);

            $table->unsignedBigInteger('retrying_count')
                ->nullable();

            $table->unsignedBigInteger('failed_count')
                ->default(0);

            $table->unsignedBigInteger('oldest_pending_seconds')
                ->nullable();

            $table->timestamp('captured_at');

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->unique(
                ['connection', 'queue', 'captured_at'],
                'qhs_connection_queue_capture_unique'
            );

            $table->index('captured_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('queue_health_snapshots');
    }
};