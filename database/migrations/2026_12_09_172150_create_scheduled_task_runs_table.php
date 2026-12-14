<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('scheduled_task_runs', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->uuid('run_uuid')->unique();

            $table->string('task_key', 191);
            $table->text('command');

            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();

            $table->string('status', 30)
                ->default('running');

            $table->integer('exit_code')->nullable();

            $table->unsignedBigInteger('duration_ms')
                ->nullable();

            $table->string('error_type', 100)->nullable();
            $table->text('error_message')->nullable();

            $table->string('hostname', 191)->nullable();

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(['task_key', 'scheduled_at']);
            $table->index(['task_key', 'started_at']);
            $table->index(['status', 'created_at']);
            $table->index('finished_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('scheduled_task_runs');
    }
};