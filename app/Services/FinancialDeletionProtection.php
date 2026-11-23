<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class FinancialDeletionProtection
{
    public function assertLeadMayBeDeleted(string $leadId): void
    {
        foreach (['vouchers', 'lead_vendor_payments', 'vendor_refunds', 'customer_payment_reversals', 'followup_deletion_audits'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('lead_id', $leadId)->exists()) $this->deny();
        }
        foreach (['payment_audit_trail', 'lead_refunds'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->whereIn('lead_followup_id',
                DB::table('lead_followups')->select('id')->where('lead_id', $leadId))->exists()) $this->deny();
        }
    }

    public function assertFollowupMayBeDeleted(string $leadId): void
    {
        // Any follow-up may be a pricing/receipt/refund ancestor. Retain the entire financial booking history.
        $this->assertLeadMayBeDeleted($leadId);
    }

    private function deny(): void
    {
        throw new ConflictHttpException('Financial history must be retained. Reverse the exact payment installment instead.');
    }
}
