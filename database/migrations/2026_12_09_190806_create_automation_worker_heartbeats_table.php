<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create(
            'automation_worker_heartbeats',
            function (Blueprint $table) {
                $table->bigIncrements('id');

                $table->string('worker_key', 64)->unique();
                $table->string('connection', 100);
                $table->string('queue', 191);
                $table->string('hostname', 191);
                $table->unsignedBigInteger('process_id');

                $table->string('status', 30)
                    ->default('running');

                $table->timestamp('started_at');
                $table->timestamp('last_seen_at');
                $table->timestamp('stopped_at')->nullable();

                $table->string('current_job_uuid', 191)
                    ->nullable();

                $table->string('current_job_class', 255)
                    ->nullable();

                $table->timestamp('current_job_started_at')
                    ->nullable();

                $table->json('metadata')->nullable();

                $table->timestamps();

                $table->index([
                    'connection',
                    'queue',
                    'status',
                ]);

                $table->index('last_seen_at');
            }
        );
    }

    public function down()
    {
        Schema::dropIfExists(
            'automation_worker_heartbeats'
        );
    }
};