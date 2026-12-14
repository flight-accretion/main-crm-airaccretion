<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('automation_incidents', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->uuid('incident_uuid')->unique();

            $table->string('component_type', 50);
            $table->string('component_key', 191);

            $table->string('error_type', 100);

            $table->string('fingerprint', 64)->index();

            $table->string('active_fingerprint', 64)
                ->nullable()
                ->unique();

            $table->string('status', 30)
                ->default('open');

            $table->string('severity', 20)
                ->default('warning');

            $table->timestamp('first_failed_at');
            $table->timestamp('last_failed_at');

            $table->unsignedBigInteger('failure_count')
                ->default(1);

            $table->text('last_error')->nullable();

            $table->timestamp('recovered_at')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->text('resolution_reason')->nullable();

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(['component_key', 'status']);
            $table->index(['status', 'severity']);
            $table->index('first_failed_at');
            $table->index('last_failed_at');
            $table->index('recovered_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('automation_incidents');
    }
};