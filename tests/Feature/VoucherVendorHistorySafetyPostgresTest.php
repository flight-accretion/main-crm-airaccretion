<?php
namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadRide, LeadVendorPayment, LeadVendorPaymentDetail, PaymentAuditTrail, Service, User, UserType, Vendor, VendorPayment, Voucher};
use App\Models\Invoice;
use App\Models\InvoiceRegenerationLog;
use App\Models\InvoiceVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Legacy vouchers can hold two vendor-payment parents for the SAME vendor
 * (created by historical concurrent saves). storeVoucher() keyed old history
 * by vendor, so one parent's payments/refunds could overwrite the other's and
 * be orphaned on save. Such saves must be rejected without any change until an
 * authorized financial reconciliation. Isolated QA PostgreSQL; rolled back.
 */
class VoucherVendorHistorySafetyPostgresTest extends IsolatedWave2PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path)) (require $path)->up();
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
    }

    protected function fixture(float $customer = 28000, float $vendor = 20000): array
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->id = (string) Str::uuid();
        $lead->saveQuietly();
        $followup = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $followup->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => 4,
            'total_amount' => $customer, 'service_amount' => $customer, 'discount_amount' => 0,
            'pricing_revision' => true, 'received_amount' => 14000, 'file' => null,
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->saveQuietly();
        $audit = new PaymentAuditTrail();
        $audit->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id, 'paid_amount' => 14000,
            'payment_status' => 1, 'paid_date' => now(), 'payment_method' => 'Bank Transfer', 'created_by' => auth()->id()])->saveQuietly();
        $ops = User::where('status', 1)->whereHas('userType', fn ($q) => $q->where('user_type', UserType::OPERATIONS_MANAGER))->first();
        $service = Service::where('service', 'Wave One Invoice QA')->first();
        $vendorRow = Vendor::where('email', 'invoice-vendor@wave1.invalid')->first();
        if (!$ops || !$service || !$vendorRow) $this->markTestSkipped('QA seed lacks Operations user, service or vendor.');
        $voucher = Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'operation_team_user_id' => $ops->id, 'status' => 1]);
        $payload = ['lead_id' => $lead->id, 'client_name' => $lead->client->name, 'client_email' => $lead->client->email,
            'client_phone' => '9999990007', 'operation_team_user_id' => $ops->id,
            'services' => [['service_id' => $service->id, 'vendor_id' => $vendorRow->id, 'amount' => $customer, 'vendor_amount' => $vendor]],
            'passengers' => [['name' => 'History Safety Passenger', 'age' => 30]]];
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
        return [$lead, $voucher, $payload, $vendorRow];
    }

    /** Legacy shape: a second parent for the same vendor with copied detail rows (as created by a concurrent save). */
    protected function twinParent(Voucher $voucher): array
    {
        $first = LeadVendorPayment::where('voucher_id', $voucher->id)->sole();
        $second = $first->replicate();
        $second->id = (string) Str::uuid();
        $second->save();
        foreach (LeadVendorPaymentDetail::where('lead_vendor_payment_id', $first->id)->get() as $detail) {
            $copy = $detail->replicate();
            $copy->id = (string) Str::uuid();
            $copy->lead_vendor_payment_id = $second->id;
            $copy->save();
        }
        return [$first, $second];
    }

    protected function pay(LeadVendorPayment $parent, float $amount): VendorPayment
    {
        $payment = VendorPayment::create(['id' => (string) Str::uuid(), 'lead_vendor_payment_id' => $parent->id,
            'payment_method' => 'Bank Transfer', 'paid_amount' => $amount, 'paid_date' => now()->toDateString(), 'status' => 1]);
        $parent->update(['payment_status' => 'paid']);
        return $payment;
    }

    protected function refund(Lead $lead, LeadVendorPayment $parent, float $amount): string
    {
        $id = (string) Str::uuid();
        DB::table('vendor_refunds')->insert(['id' => $id, 'lead_id' => $lead->id, 'lead_vendor_payment_id' => $parent->id,
            'vendor_id' => $parent->vendor_id, 'refund_amount' => $amount, 'refund_date' => now()->toDateString(),
            'refund_type' => 'partial', 'refund_reason' => 'History safety synthetic refund', 'created_by' => auth()->id(),
            'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }

    protected function financialSnapshot(Voucher $voucher, Lead $lead): array
    {
        $parents = LeadVendorPayment::where('voucher_id', $voucher->id)->pluck('id');
        return [
            'parents' => LeadVendorPayment::where('voucher_id', $voucher->id)->orderBy('id')->get()->toJson(),
            'details' => LeadVendorPaymentDetail::whereIn('lead_vendor_payment_id', $parents)->orderBy('id')->get()->toJson(),
            'payments' => DB::table('vendor_payments')->orderBy('id')->get()->toJson(),
            'refunds' => DB::table('vendor_refunds')->where('lead_id', $lead->id)->orderBy('id')->get()->toJson(),
            'followups' => DB::table('lead_followups')->where('lead_id', $lead->id)->orderBy('id')->get()->toJson(),
            'client' => json_encode(DB::table('clients')->where('id', $lead->client_id)->first()),
            'audits' => DB::table('payment_audit_trail')->orderBy('id')->get()->toJson(),
        ];
    }

    /** @dataProvider ambiguousHistory */
    public function test_save_is_rejected_without_changes_when_a_vendor_has_two_parents(string $placement): void
    {
        [$lead, $voucher, $payload] = $this->fixture();
        [$first, $second] = $this->twinParent($voucher);
        match ($placement) {
            'payment on first parent' => $this->pay($first, 20000),
            'payment on second parent' => $this->pay($second, 20000),
            'payments on both parents' => [$this->pay($first, 12000), $this->pay($second, 8000)],
            'refund on first parent' => $this->refund($lead, $first, 2000),
            'refund on second parent' => $this->refund($lead, $second, 2000),
            'no history' => null,
        };
        $before = $this->financialSnapshot($voucher, $lead);

        // The user has removed the duplicate row; the save would otherwise merge/orphan history.
        $payload['client_name'] = 'Changed Name Must Roll Back';
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHas('error');

        $this->assertStringContainsString('duplicate vendor-payment records', (string) session('error'));
        $this->assertStringContainsString('financial review', (string) session('error'));
        $this->assertSame($before, $this->financialSnapshot($voucher, $lead));
    }

    public function ambiguousHistory(): array
    {
        return [
            'payment on first parent' => ['payment on first parent'],
            'payment on second parent' => ['payment on second parent'],
            'payments on both parents' => ['payments on both parents'],
            'refund on first parent' => ['refund on first parent'],
            'refund on second parent' => ['refund on second parent'],
            'no history' => ['no history'],
        ];
    }

    private function invoiceFixture(): array
    {
        if (!Schema::hasTable('invoice_versions')) {
            require_once database_path('migrations/2026_11_21_143358_create_invoice_versions_table.php');
            (new \CreateInvoiceVersionsTable())->up();
        }
        Storage::fake('local');

        return $this->fixture();
    }

    /** @dataProvider unsafeInvoiceActions */
    public function test_live_invoice_action_is_blocked_without_writes(string $method, string $action): void
    {
        [$lead, $voucher] = $this->invoiceFixture();
        [$first, $second] = $this->twinParent($voucher);
        $this->pay($first, 12000);
        $this->refund($lead, $second, 2000);
        $invoice = $action === 'regenerate' ? Invoice::create([
            'id' => (string) Str::uuid(),
            'invoice_id' => 'INV-QA-'.Str::random(8),
            'voucher_id' => $voucher->id,
            'status' => 2,
            'finalized_date' => now()->toDateString(),
        ]) : null;
        $before = $this->financialSnapshot($voucher, $lead);
        $invoiceBefore = $invoice?->fresh()->getAttributes();
        $versionCount = InvoiceVersion::count();
        $regenerationCount = InvoiceRegenerationLog::count();
        $url = route('admin.account.invoices.'.$action, $invoice?->id ?? $voucher->id);

        if ($method === 'GET') {
            $this->get($url)->assertRedirect(route('admin.account.invoices'))
                ->assertSessionHas('error', fn ($message) => str_contains($message, 'Financial Review Required'));
            $this->get(route('admin.account.invoices'))->assertOk()->assertSee('Financial Review Required');
        } else {
            $payload = $method === 'PUT' ? ['company_name' => 'Synthetic QA Company'] : [];
            $response = $this->json($method, $url, $payload)->assertStatus(422)->assertJsonPath('success', false);
            $this->assertStringContainsString('Financial Review Required', $response->json('message'));
            $this->call($method, $url, $payload)->assertRedirect(route('admin.account.invoices'))
                ->assertSessionHas('error', fn ($message) => str_contains($message, 'Financial Review Required'));
        }

        $this->assertSame($before, $this->financialSnapshot($voucher, $lead));
        $this->assertSame($versionCount, InvoiceVersion::count());
        $this->assertSame($regenerationCount, InvoiceRegenerationLog::count());
        $this->assertSame($invoiceBefore, Invoice::where('voucher_id', $voucher->id)->first()?->getAttributes());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function unsafeInvoiceActions(): array
    {
        return [
            'HTML preview' => ['GET', 'preview'],
            'inline PDF' => ['GET', 'pdf'],
            'PDF download' => ['GET', 'download'],
            'regenerate finalized legacy invoice' => ['POST', 'regenerate'],
            'generate initial invoice' => ['POST', 'generate'],
            'create invoice through GST' => ['PUT', 'update-gst-info'],
        ];
    }

    public function test_duplicate_parent_invoice_queue_and_details_show_review_without_live_totals(): void
    {
        [$lead, $voucher] = $this->invoiceFixture();
        $this->postJson(route('admin.account.invoices.generate', $voucher))->assertOk();
        $invoice = Invoice::where('voucher_id', $voucher->id)->sole();
        $version = $invoice->versions()->sole();
        $unchangedInvoice = $invoice->getAttributes();
        $unchangedVersion = $version->getAttributes();
        $savedPdf = Storage::disk('local')->get($version->pdf_path);
        $lead->leadFollowups()->update(['status' => LeadFollowup::STATUS_RIDE_COMPLETED]);
        $this->twinParent($voucher);
        $before = $this->financialSnapshot($voucher, $lead);
        $page = $this->get(route('admin.account.invoices', ['client_id' => $lead->client_id, 'per_page' => 100]))->assertOk();
        $row = $page->viewData('invoicesData')->firstWhere('id', $voucher->id);
        $this->assertNotNull($row);
        $this->assertSame('financial_review_required', $row['invoice_sync_status']);
        $this->assertNull($row['payment']['total_amount']);
        $this->assertNull($row['payment']['balance']);
        $this->assertNull($row['profit_loss']);
        $page->assertSee('Financial Review Required');

        $this->getJson(route('admin.account.invoices.show', $voucher), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertJsonPath('data.invoiceSync.status', 'financial_review_required')
            ->assertJsonPath('data.invoiceSync.current_amount', null)
            ->assertJsonPath('data.invoiceData.payment.total_amount', null)
            ->assertJsonPath('data.invoiceVersions.0.id', $version->id);
        $this->postJson(route('admin.account.invoices.finalize', $voucher))->assertUnprocessable();
        $this->get(route('admin.account.invoices.versions.download', $version))->assertOk();
        $this->assertSame($unchangedInvoice, $invoice->fresh()->getAttributes());
        $this->assertSame($unchangedVersion, $version->fresh()->getAttributes());
        $this->assertSame($savedPdf, Storage::disk('local')->get($version->pdf_path));
        $this->assertSame($before, $this->financialSnapshot($voucher, $lead));
    }

    public function test_owner_uses_shared_invoice_voucher_and_completed_ride_guards(): void
    {
        [$lead, $voucher, $payload] = $this->invoiceFixture();
        $this->actingAs(User::where('email', 'owner@wave1.invalid')->firstOrFail());
        $this->postJson(route('admin.account.invoices.generate', $voucher))->assertOk()->assertJsonPath('success', true);
        $invoice = Invoice::where('voucher_id', $voucher->id)->sole();
        $version = $invoice->versions()->sole();
        $pdf = Storage::disk('local')->get($version->pdf_path);
        $this->postJson(route('admin.account.invoices.regenerate', $invoice))->assertOk()->assertJsonPath('success', true);

        $lead->leadFollowups()->update(['status' => LeadFollowup::STATUS_RIDE_COMPLETED]);
        $ride = LeadRide::create([
            'id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'Mumbai', 'to_place' => 'Pune',
            'from_date' => '2026-10-20 09:00:00', 'to_date' => '2026-10-20 10:00:00', 'is_tba' => false,
        ]);
        $this->postJson(route('admin.rides.ride-status.update-status', $ride), ['status' => 7, 'total_amount' => 28000])
            ->assertStatus(409)->assertJsonPath('success', false);

        $this->twinParent($voucher);
        $before = $this->financialSnapshot($voucher, $lead);
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'duplicate vendor-payment records'));
        $this->get(route('admin.account.invoices.preview', $voucher))->assertRedirect(route('admin.account.invoices'));
        $this->postJson(route('admin.account.invoices.regenerate', $invoice))->assertStatus(422);
        $this->assertSame(2, $invoice->versions()->count());
        $this->assertSame($pdf, Storage::disk('local')->get($version->pdf_path));
        $this->assertSame($before, $this->financialSnapshot($voucher, $lead));
    }

    public function test_normal_invoice_and_explicit_history_remain_available(): void
    {
        [$lead, $voucher] = $this->invoiceFixture();
        $url = fn ($action) => route('admin.account.invoices.'.$action, $voucher->id);
        $this->get($url('preview'))->assertOk()->assertSee('28,000.00');
        $this->get($url('pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($url('download'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson($url('generate'))->assertOk()->assertJsonPath('success', true);
        $this->postJson($url('regenerate'))->assertOk()->assertJsonPath('success', true);
        $this->getJson($url('show'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertJsonPath('data.invoiceData.payment.total_amount', 28000);

        $invoice = Invoice::where('voucher_id', $voucher->id)->sole();
        $version = $invoice->versions()->where('version_number', 2)->sole();
        $attributes = $version->getAttributes();
        $pdf = Storage::disk('local')->get($version->pdf_path);
        [, $duplicate] = $this->twinParent($voucher);
        $lead->leadFollowups()->update(['status' => LeadFollowup::STATUS_CONFIRMED]);

        $this->get(route('admin.account.invoices'))->assertOk()->assertSee($invoice->invoice_id);
        $this->getJson($url('show'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertJsonPath('data.invoiceData.payment.total_amount', null)
            ->assertJsonPath('data.invoiceSync.saved_amount', 28000)
            ->assertJsonPath('data.invoiceSync.latest_version', 2);
        $this->postJson($url('regenerate'))->assertStatus(422);
        $this->putJson($url('update-gst-info'), ['company_name' => 'Changed QA Company'])->assertStatus(422);
        foreach ([$url('pdf'), $url('download'), route('admin.account.invoices.versions.download', $version->id)] as $pdfUrl) {
            $this->assertSame($pdf, $this->get($pdfUrl)->assertOk()->getContent());
        }
        $this->assertSame(2, $invoice->versions()->count());
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->assertSame($pdf, Storage::disk('local')->get($version->pdf_path));

        $this->actingAs(User::where('email', 'sales-executive@wave1.invalid')->firstOrFail());
        foreach (['preview', 'pdf', 'download', 'show'] as $action) {
            $this->getJson($url($action))->assertForbidden();
        }
        $this->getJson(route('admin.account.invoices.versions.download', $version->id))->assertForbidden();
        $this->postJson($url('generate'))->assertForbidden();
        $this->postJson($url('regenerate'))->assertForbidden();
        $this->putJson($url('update-gst-info'), ['company_name' => 'Changed QA Company'])->assertForbidden();

        // Simulate reconciliation of the disposable duplicate, including its copied details.
        $duplicate->delete();
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
        $this->get($url('preview'))->assertOk()->assertSee('28,000.00');
        $this->postJson($url('regenerate'))->assertOk()->assertJsonPath('success', true);
    }

    // Normal voucher: a correction saves, history is carried over and the paid status stays paid.
    public function test_normal_voucher_correction_keeps_paid_history_and_status(): void
    {
        [$lead, $voucher, $payload] = $this->fixture();
        $parent = LeadVendorPayment::where('voucher_id', $voucher->id)->sole();
        $payment = $this->pay($parent, 20000);

        $payload['services'][0]['amount'] = 27000;
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));

        $recreated = LeadVendorPayment::where('voucher_id', $voucher->id)->sole();
        $this->assertSame($recreated->id, $payment->fresh()->lead_vendor_payment_id);
        $this->assertSame('paid', $recreated->payment_status);
    }

    // Legitimate split of one service between two vendors still saves (two vendors = two keys, not a duplicate).
    public function test_service_split_between_two_vendors_still_saves(): void
    {
        [$lead, $voucher, $payload, $vendorA] = $this->fixture();
        $vendorB = Vendor::where('id', '!=', $vendorA->id)->first();
        if (!$vendorB) $this->markTestSkipped('QA seed has only one vendor.');
        $payload['services'][] = ['service_id' => $payload['services'][0]['service_id'], 'vendor_id' => $vendorB->id,
            'amount' => 0, 'vendor_amount' => 5000];

        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(session('error'), (string) session('error'));
        $this->assertSame(2, LeadVendorPayment::where('voucher_id', $voucher->id)->count());

        // A further correction of the split voucher is not mistaken for a duplicate parent.
        $payload['services'][1]['vendor_amount'] = 6000;
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
        $this->assertEquals(26000, (float) LeadVendorPayment::where('voucher_id', $voucher->id)->sum('total_vendor_service_amount'));
    }

    // Accidental duplicate billing (same service + same vendor) remains blocked.
    public function test_same_service_same_vendor_remains_blocked(): void
    {
        [, $voucher, $payload] = $this->fixture();
        $payload['services'][] = $payload['services'][0];
        $before = LeadVendorPayment::where('voucher_id', $voucher->id)->get()->toJson();

        $this->post(route('admin.vouchers.store'), $payload)->assertSessionHasErrors('services.1.service_id');
        $this->assertSame($before, LeadVendorPayment::where('voucher_id', $voucher->id)->get()->toJson());
    }

    // Completed-ride protection is unchanged: ride details are locked, an amount correction is allowed.
    public function test_completed_ride_protection_unchanged(): void
    {
        [$lead, , $payload] = $this->fixture();
        $ride = LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'Mumbai',
            'to_place' => 'Pune', 'from_date' => '2026-10-20 09:00:00', 'to_date' => '2026-10-20 10:00:00', 'is_tba' => false]);
        $done = LeadFollowup::where('lead_id', $lead->id)->firstOrFail()->replicate();
        $done->forceFill(['id' => (string) Str::uuid(), 'status' => 5, 'received_amount' => null])->saveQuietly();

        $payload['rides'] = [['from_place' => 'Goa', 'to_place' => 'Pune', 'service_date' => '2026-10-20', 'time_from' => '09:00', 'time_to' => '10:00']];
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHas('error');
        $this->assertSame('Mumbai', $ride->fresh()->from_place);

        $payload['rides'][0]['from_place'] = 'Mumbai';
        $payload['services'][0]['amount'] = 27500;
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
    }
}
