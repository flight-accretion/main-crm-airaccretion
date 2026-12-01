<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incentive Eligibility Slab: a monetary threshold separate from the assigned
 * monthly target. Additive and nullable only. Existing targets are NOT
 * backfilled: a null slab keeps the incentive locked at zero until HR / Super
 * Admin configures it (approved rules 4-5).
 */
class AddIncentiveEligibilitySlabAmountToTargets extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('targets', 'incentive_eligibility_slab_amount')) {
            return;
        }

        Schema::table('targets', function (Blueprint $table) {
            // Same money precision as targets.target_amount / achieved_amount.
            $table->decimal('incentive_eligibility_slab_amount', 15, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('targets', 'incentive_eligibility_slab_amount')) {
            return;
        }

        Schema::table('targets', function (Blueprint $table) {
            $table->dropColumn('incentive_eligibility_slab_amount');
        });
    }
}
