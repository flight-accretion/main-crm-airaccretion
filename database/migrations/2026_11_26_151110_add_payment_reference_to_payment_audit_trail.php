<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPaymentReferenceToPaymentAuditTrail extends Migration
{
    public function up(): void
    {
        Schema::table('payment_audit_trail', function (Blueprint $table) {
            $table->string('payment_reference', 150)
                ->nullable()
                ->index();
        });
    }

    public function down(): void
    {
        Schema::table('payment_audit_trail', function (Blueprint $table) {
            $table->dropIndex(['payment_reference']);
            $table->dropColumn('payment_reference');
        });
    }
}