<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCancellationFieldsToLeadRidesTable extends Migration
{
    public function up()
    {
        Schema::table('lead_rides', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();

            $table->index(
                ['lead_id', 'cancelled_at'],
                'lead_rides_active_lookup_idx'
            );
        });
    }

    public function down()
    {
        Schema::table('lead_rides', function (Blueprint $table) {
            $table->dropIndex('lead_rides_active_lookup_idx');
            $table->dropColumn([
                'cancelled_at',
                'cancelled_by',
                'cancellation_reason',
            ]);
        });
    }
}
