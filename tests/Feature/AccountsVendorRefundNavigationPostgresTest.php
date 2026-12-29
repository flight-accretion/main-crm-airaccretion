<?php

namespace Tests\Feature;

use App\Models\{Lead, LeadVendorPayment, User, UserType, Vendor, VendorRefund};
use App\Services\AirpointsIntegrationService;
use Illuminate\Support\Facades\{DB, Http, Mail, Notification};
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Approved D-03: Accounts roles see the existing Accounts Vendor Refunds page (route admin.account.vendor-refunds,
 * unchanged role:ADMIN_ROLES,ACCOUNTS_ROLES,OWNER) in their sidebar, with the existing account_vendor_refund
 * count from SidebarPendingCounts (status <> Completed). Other roles' navigation is unchanged. Rolls back.
 */
class AccountsVendorRefundNavigationPostgresTest extends IsolatedWave2PostgresTestCase
{
    private User $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Http::fake();
        $this->mock(AirpointsIntegrationService::class);
        $this->accounts = User::where('email', 'accounts@wave1.invalid')->firstOrFail();
        $this->assertSame(UserType::ACCOUNTS_MANAGER, $this->accounts->userType->user_type);
    }

    private function user(string $role): User
    {
        $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);
        return User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Nav '.$role, 'email' => 'nav-'.Str::random(10).'@wave1.invalid',
            'password' => bcrypt('synthetic-only'), 'status' => 1, 'user_type_id' => $type->id]);
    }

    /** Sidebar links to the account Vendor Refunds page and their badge text (null when no badge). */
    private function vendorRefundLinks(User $user, string $page): array
    {
        app()->forgetInstance(\App\Services\SidebarPendingCounts::class);
        $response = $this->actingAs($user)->get($page);
        $this->assertContains($response->getStatusCode(), [200], $user->userType->user_type.' '.$page);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $links = [];
        foreach ((new \DOMXPath($dom))->query('//aside//a[@href]') as $a) {
            if (parse_url($a->getAttribute('href'), PHP_URL_PATH) !== '/vendor-refunds') continue;
            $badge = (new \DOMXPath($dom))->query('.//*[@data-pending-queue="account_vendor_refund"]', $a)->item(0);
            $links[] = $badge ? trim($badge->textContent) : null;
        }
        return $links;
    }

    private function pendingRefund(LeadVendorPayment $booking, Vendor $vendor): VendorRefund
    {
        return VendorRefund::forceCreate(['id' => (string) Str::uuid(), 'lead_id' => $booking->lead_id, 'lead_vendor_payment_id' => $booking->id,
            'vendor_id' => $vendor->id, 'cancellation_amount' => 0, 'refund_amount' => 0, 'no_refund_required' => false,
            'status' => VendorRefund::STATUS_PENDING, 'created_by' => $this->accounts->id]);
    }

    private function booking(): LeadVendorPayment
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->forceFill(['id' => (string) Str::uuid(), 'extra_service_quote' => null])->saveQuietly();
        return LeadVendorPayment::forceCreate(['id' => (string) Str::uuid(), 'lead_id' => $lead->id]);
    }

    public function test_accounts_manager_sees_vendor_refunds_with_the_pending_count_through_zero_one_many_and_processing(): void
    {
        $page = route('admin.account.dashboard', [], false);
        $vendor = Vendor::firstOrFail();
        $evidence = ['existing_pending' => VendorRefund::where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', VendorRefund::STATUS_COMPLETED))->pluck('id')->all()];

        // Zero: every existing refund completed (inside this test's transaction only).
        DB::table('vendor_refunds')->update(['status' => VendorRefund::STATUS_COMPLETED]);
        $this->assertSame([null], $this->vendorRefundLinks($this->accounts, $page), 'link without badge at zero');
        $this->actingAs($this->accounts)->get(route('admin.account.vendor-refunds'))->assertOk();

        // One.
        $first = $this->booking();
        $one = $this->pendingRefund($first, $vendor);
        app()->forgetInstance(\App\Services\SidebarPendingCounts::class);
        $this->assertSame(['1'], $this->vendorRefundLinks($this->accounts, $page));

        // Many: two more on another vendor booking.
        $second = $this->booking();
        $two = $this->pendingRefund($second, $vendor);
        $three = $this->pendingRefund($second, $vendor);
        $this->assertSame(['3'], $this->vendorRefundLinks($this->accounts, $page));
        $this->assertSame(3, app(\App\Services\SidebarPendingCounts::class)->countFor($this->accounts->fresh(), 'account_vendor_refund'));

        // Processing: an unapproved refund cannot be marked done; once approved, Mark Done completes it (refund due is zero).
        $this->actingAs($this->accounts)->postJson(route('admin.operations.vendor-refunds.mark-done', $first))->assertStatus(422);
        $this->actingAs($this->accounts)->postJson(route('admin.refunds.vendor-approval', $first), ['decision' => 'approve'])->assertOk();
        $this->actingAs($this->accounts)->postJson(route('admin.operations.vendor-refunds.mark-done', $first))->assertOk();
        $this->assertSame(VendorRefund::STATUS_COMPLETED, (int) $one->fresh()->status);
        $this->assertSame(['2'], $this->vendorRefundLinks($this->accounts, $page));

        $evidence += ['one' => $one->id, 'many' => [$one->id, $two->id, $three->id], 'processed' => $one->id, 'badges' => ['0' => null, '1' => '1', '3' => '3', 'after_mark_done' => '2']];
        if ($dir = getenv('CRM_BALANCE_EVIDENCE_DIR')) file_put_contents($dir.'/../accounts-vendor-refund-badge.json', json_encode($evidence, JSON_PRETTY_PRINT));
    }

    public function test_link_is_shown_once_to_accounts_and_admin_roles_and_not_to_others(): void
    {
        $expect = [
            UserType::SENIOR_ACCOUNTS_MANAGER => 1, UserType::ACCOUNTS_MANAGER => 1, UserType::ACCOUNTS_EXECUTIVE => 1,
            UserType::SUPER_ADMIN => 1, UserType::ADMIN => 1,
            // Unchanged: these roles never had the account list in their sidebar.
            // Owner authorises as Super Admin (UserType::authorizationRole), so it already had the shared-sidebar link.
            UserType::OWNER => 1, UserType::SENIOR_OPERATIONS_MANAGER => 0, UserType::OPERATIONS_MANAGER => 0, UserType::OPERATIONS_EXECUTIVE => 0,
            UserType::SENIOR_SALES_MANAGER => 0, UserType::SALES_MANAGER => 0, UserType::SALES_EXECUTIVE => 0, UserType::HR => 0,
        ];
        $pages = [UserType::OWNER => '/owner/dashboard', UserType::HR => '/admin/hr'];
        foreach ($expect as $role => $count) {
            $page = $pages[$role] ?? (in_array($role, UserType::ACCOUNTS_ROLES, true) ? '/admin/account/dashboard'
                : (in_array($role, UserType::OPERATIONS_ROLES, true) ? '/admin/operations/dashboard' : '/admin/upcoming-follow-up'));
            $this->assertCount($count, $this->vendorRefundLinks($this->user($role), $page), $role);
        }
        // Backend access is unchanged: the same route decision as before for a role without the link.
        $this->actingAs($this->user(UserType::OPERATIONS_MANAGER))->get(route('admin.account.vendor-refunds'))->assertForbidden();
        $this->actingAs($this->user(UserType::ACCOUNTS_EXECUTIVE))->get(route('admin.account.vendor-refunds'))->assertOk();
    }
}
