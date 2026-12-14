<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('queue_job_executions', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->uuid('execution_uuid')->unique();

            $table->string('job_uuid', 191)->nullable();
            $table->string('correlation_id', 191)->nullable();

            $table->string('job_class', 255);

            $table->string('connection', 100);
            $table->string('queue', 100);

            $table->unsignedInteger('attempt')->default(1);

            $table->unsignedInteger('max_attempts')
                ->nullable();

            $table->string('status', 30)
                ->default('processing');

            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('next_retry_at')->nullable();

            $table->unsignedBigInteger('duration_ms')
                ->nullable();

            $table->string('error_type', 100)->nullable();
            $table->text('error_message')->nullable();

            $table->string('hostname', 191)->nullable();

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(['job_uuid', 'attempt']);
            $table->index('correlation_id');
            $table->index(['connection', 'queue', 'status']);
            $table->index(['job_class', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index('finished_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('queue_job_executions');
    }
};