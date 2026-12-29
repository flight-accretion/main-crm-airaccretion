<?php

namespace Tests\Feature;

use App\Models\{Client, CustomerRefundSettlement, CustomerRefundTransaction, Invoice, Lead, LeadFollowup, LeadRefund, LeadRide, LeadVendorPayment, OperationCase, PaymentAuditTrail, RideCompletionWork, User, UserType, Vendor, VendorPayment, VendorRefund, Voucher};
use App\Services\AirpointsIntegrationService;
use App\Services\Operations\VendorBillFollowupService;
use App\Services\Operations\RefundSummaryService;
use App\Services\Review\ReviewWorkflowService;
use App\Services\Rides\RideCompletionRecovery;
use App\Services\SidebarPendingCounts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedWave2PostgresTestCase;

class RideCompletionClosurePostgresTest extends IsolatedWave2PostgresTestCase
{
    private function fixture(string $name, int $status, float $paid, bool $future = false): array
    {
        $actor = User::where('email', 'super-admin@wave1.invalid')->sole();
        $client = Client::forceCreate([
            'id' => Str::uuid(), 'name' => $name, 'email' => Str::uuid().'@wave1.invalid',
            'contact_number' => '98'.random_int(10000000, 99999999), 'status' => 1,
        ]);
        $lead = Lead::forceCreate([
            'id' => Str::uuid(), 'client_id' => $client->id, 'representative_user_id' => $actor->id,
        ]);
        $followup = $this->append($lead, $actor, $status, now()->subDays(3), ['total_amount' => 500, 'pricing_revision' => true]);
        if ($paid > 0) {
            PaymentAuditTrail::create([
                'id' => Str::uuid(), 'lead_followup_id' => $followup->id, 'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
                'paid_amount' => $paid, 'paid_date' => now()->subMonth(), 'payment_method' => 'Bank Transfer', 'created_by' => $actor->id,
            ]);
        }
        $day = $future ? now()->addHours(6) : now()->subDay();
        $ride = LeadRide::create([
            'id' => Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'QA Origin', 'to_place' => 'QA Destination',
            'from_date' => $day, 'to_date' => $day->copy()->addHour(),
        ]);
        $voucher = Voucher::create(['id' => Str::uuid(), 'lead_id' => $lead->id, 'created_by' => $actor->id, 'status' => 1]);
        return [$actor, $lead, $ride, $voucher];
    }

    private function append(Lead $lead, User $actor, int $status, $date, array $attributes = []): LeadFollowup
    {
        return LeadFollowup::forceCreate($attributes + [
            'id' => Str::uuid(), 'lead_id' => $lead->id, 'status' => $status,
            'followed_by' => $actor->id, 'created_at' => $date, 'followup_note' => 'Closure QA',
        ]);
    }

    public function test_partial_payment_screen_and_downloads_share_eligible_leads_and_amounts(): void
    {
        $marker = 'RIDE-QA-'.Str::random(9);
        [$actor, $ordinary] = $this->fixture($marker.' Ordinary', 1, 200);
        [, $restored] = $this->fixture($marker.' Restored', 5, 200);
        $this->append($restored, $actor, 2, now()->subDay());
        $this->fixture($marker.' Fully paid', 4, 500);
        $this->fixture($marker.' No approved money', 4, 0);
        $this->actingAs($actor)->postJson(route('admin.leads.follow-up.store', $restored), [
            'status' => 5, 'notes' => 'Correct historical cancellation',
        ])->assertOk();
        $this->append($ordinary, $actor, 10, now()->addMinute());
        $this->append($restored, $actor, 11, now()->addMinute());

        $filters = ['name' => $marker, 'status' => [4]];
        $screen = $this->get(route('admin.rides.ride-status', $filters))->assertOk();
        $rides = collect($screen->viewData('ridesData'))->keyBy('lead_id');
        $this->assertEqualsCanonicalizing([$ordinary->id, $restored->id], $rides->keys()->all());
        foreach ($rides as $row) {
            $this->assertEquals(500, $row['total_amount']);
            $this->assertEquals(200, $row['received_amount']);
            $this->assertEquals(300, $row['balance_amount']);
        }
        $this->assertEquals(5, $rides[(string) $restored->id]['status']);
        $screen->assertSee($marker.' Ordinary')->assertSee($marker.' Restored')->assertDontSee($marker.' Fully paid');

        foreach (['csv' => 'Csv', 'xlsx' => 'Xlsx'] as $format => $reader) {
            $download = $this->get(route('admin.rides.ride-status.export', $filters + ['format' => $format]))->assertOk();
            $this->assertStringContainsString('.'.$format, $download->headers->get('content-disposition'));
            $path = $download->baseResponse->getFile()->getPathname();
            $sheet = IOFactory::createReader($reader)->load($path);
            $rows = $sheet->getActiveSheet()->toArray();
            $sheet->disconnectWorksheets();
            $this->assertCount(3, $rows);
            $this->assertEqualsCanonicalizing([$marker.' Ordinary', $marker.' Restored'], array_column(array_slice($rows, 1), 1));
            foreach (array_slice($rows, 1) as $row) {
                $this->assertStringContainsString('200.00/₹500.00', $row[11]);
                $this->assertEquals(300, $row[13]);
                if ($row[1] === $marker.' Restored') {
                    $this->assertSame('Ride Completed', $row[12]);
                }
            }
        }
    }

    public function test_completed_future_ride_is_actionable_only_when_explicitly_requested(): void
    {
        [$actor, $lead, $ride] = $this->fixture('Upcoming restoration QA', 5, 100, true);
        $this->append($lead, $actor, 2, now()->subDay());
        $this->actingAs($actor)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => 5, 'notes' => 'Restore terminal booking',
        ])->assertOk();
        $this->append($lead, $actor, 11, now()->addMinute());
        $this->assertDatabaseMissing('ride_completion_work', ['lead_id' => $lead->id]);

        $dates = ['from_date' => now()->subDay()->toDateString(), 'to_date' => now()->addDays(2)->toDateString()];
        $this->get(route('admin.rides.upcoming', $dates))->assertOk()->assertDontSee((string) $ride->id);
        $this->get(route('admin.rides.upcoming', $dates + ['status' => 5]))->assertOk()->assertSee((string) $ride->id);
        $events = route('admin.rides.calendar.events', $dates);
        $this->getJson($events)->assertOk()->assertDontSee((string) $ride->id);
        $this->getJson(route('admin.rides.calendar.events', $dates + ['status' => 5]))->assertOk()->assertSee((string) $ride->id);
        $ride->update(['from_date' => now()->subHours(2), 'to_date' => now()->subHour()]);
        $this->getJson($events)->assertOk()->assertSee((string) $ride->id);
    }

    public function test_command_recovers_after_interruption_immediately_after_status_write(): void
    {
        [$actor, $lead, , $voucher] = $this->fixture('Recovery interruption QA', 1, 200);
        $this->partialMock(RideCompletionRecovery::class, fn ($mock) =>
            $mock->shouldReceive('run')->once()->andThrow(new \RuntimeException('simulated interruption')));
        $this->actingAs($actor)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => 5, 'notes' => 'First-time completion',
        ])->assertOk()->assertJsonPath('data.completion_warnings.0', 'downstream recovery');

        $work = RideCompletionWork::where('lead_id', $lead->id)->sole();
        $this->assertDatabaseHas('lead_followups', ['id' => $work->id, 'status' => 5]);
        $this->assertNull($work->finished_at);
        $this->assertDatabaseMissing('invoices', ['voucher_id' => $voucher->id]);
        $this->app->forgetInstance(RideCompletionRecovery::class);
        $this->mock(AirpointsIntegrationService::class, function ($mock) {
            $mock->shouldReceive('checkRideSynced')->once()->andReturn(['success' => true, 'synced' => true, 'point_claim_id' => 41]);
            $mock->shouldNotReceive('processCompletedRide');
        });

        $this->assertSame(0, Artisan::call('rides:recover-completions', ['--completion' => $work->id]));
        $this->assertNotNull($work->fresh()->finished_at);
        $this->assertSame(0, Artisan::call('rides:recover-completions', ['--completion' => $work->id]));
        $this->assertSame(1, Invoice::where('voucher_id', $voucher->id)->count());
        $this->assertSame(1, OperationCase::where('lead_id', $lead->id)->where('type', OperationCase::TYPE_REVIEW)->count());
    }

    public function test_airpoints_uncertain_attempt_is_reconciled_without_resubmission(): void
    {
        [$actor, $lead] = $this->fixture('Recovery Airpoints QA', 1, 200);
        $this->mock(AirpointsIntegrationService::class, function ($mock) {
            $mock->shouldReceive('checkRideSynced')->times(4)->andReturn(
                ['success' => false, 'synced' => false],
                ['success' => true, 'synced' => false],
                ['success' => true, 'synced' => false],
                ['success' => true, 'synced' => true, 'point_claim_id' => 42]
            );
            $mock->shouldReceive('processCompletedRide')->once()->andReturn(['success' => false, 'message' => 'Timed out']);
        });
        $this->actingAs($actor)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => 5, 'notes' => 'First-time completion',
        ])->assertOk()->assertJsonPath('data.completion_warnings.0', 'Airpoints');

        $work = RideCompletionWork::where('lead_id', $lead->id)->sole();
        $this->assertNull($work->airpoints_attempted_at);
        $recovery = app(RideCompletionRecovery::class);
        $this->assertSame(['Airpoints'], $recovery->run($work->id)['completion_warnings']);
        $this->assertSame(['Airpoints'], $recovery->run($work->id)['completion_warnings']);
        $this->assertNotNull($work->fresh()->airpoints_attempted_at);
        $this->assertSame([], $recovery->run($work->id)['completion_warnings']);
        $this->assertSame([], $recovery->run($work->id)['completion_warnings']);
    }

    public function test_each_local_step_can_fail_then_recover_without_repeating_successful_work(): void
    {
        [$actor, $lead, $ride, $voucher] = $this->fixture('Recovery local errors QA', 1, 200);
        $vendor = Vendor::where('email', 'invoice-vendor@wave1.invalid')->sole();
        LeadVendorPayment::create([
            'id' => Str::uuid(), 'lead_id' => $lead->id, 'voucher_id' => $voucher->id, 'vendor_id' => $vendor->id,
            'total_service_amount' => 500, 'total_vendor_service_amount' => 200, 'payment_status' => 0,
        ]);
        $rejectInvoice = true;
        Invoice::creating(function (Invoice $invoice) use ($voucher, &$rejectInvoice) {
            if ($rejectInvoice && (string) $invoice->voucher_id === (string) $voucher->id) {
                throw new \RuntimeException('QA invoice write failed');
            }
        });
        $this->mock(ReviewWorkflowService::class, fn ($mock) =>
            $mock->shouldReceive('startForCompletedRide')->once()->andThrow(new \RuntimeException('QA review write failed')));
        $this->mock(VendorBillFollowupService::class, fn ($mock) =>
            $mock->shouldReceive('createForCompletedRide')->once()->andThrow(new \RuntimeException('QA vendor write failed')));
        $this->mock(AirpointsIntegrationService::class, function ($mock) {
            $mock->shouldReceive('checkRideSynced')->once()->andReturn(['success' => true, 'synced' => true]);
            $mock->shouldNotReceive('processCompletedRide');
        });
        $this->actingAs($actor)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => 5, 'notes' => 'First-time completion with local failure',
        ])->assertOk()->assertJsonPath('data.completion_warnings', ['invoice generation', 'post-ride review', 'vendor follow-up']);

        $rejectInvoice = false;
        $this->app->forgetInstance(ReviewWorkflowService::class);
        $this->app->forgetInstance(VendorBillFollowupService::class);
        $work = RideCompletionWork::where('lead_id', $lead->id)->sole();
        $recovery = app(RideCompletionRecovery::class);
        $this->assertSame([], $recovery->run($work->id)['completion_warnings']);
        $before = $work->fresh()->getAttributes();
        $this->assertSame([], $recovery->run($work->id)['completion_warnings']);
        $this->assertSame($before, $work->fresh()->getAttributes());
        $this->assertSame(1, Invoice::where('voucher_id', $voucher->id)->count());
        $this->assertSame(1, OperationCase::where('lead_id', $lead->id)->where('type', OperationCase::TYPE_REVIEW)->count());
        $this->assertSame(1, OperationCase::where('lead_id', $lead->id)->where('type', OperationCase::TYPE_VENDOR_FOLLOWUP)
            ->where('metadata->ride_id', (string) $ride->id)->count());
    }

    public function test_both_remaining_operations_roles_can_complete_existing_ride_status_workflow(): void
    {
        $this->mock(AirpointsIntegrationService::class, fn ($mock) =>
            $mock->shouldReceive('checkRideSynced')->twice()->andReturn(['success' => true, 'synced' => true]));
        foreach ([UserType::SENIOR_OPERATIONS_MANAGER, UserType::OPERATIONS_EXECUTIVE] as $role) {
            [, $lead, $ride] = $this->fixture('Operations completion QA', 1, 200);
            $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);
            $actor = User::forceCreate([
                'id' => Str::uuid(), 'name' => 'Synthetic '.$role, 'email' => Str::uuid().'@wave1.invalid',
                'password' => bcrypt('synthetic-only'), 'status' => 1, 'user_type_id' => $type->id,
            ]);
            $this->actingAs($actor)->postJson(route('admin.rides.ride-status.update-status', $ride), [
                'status' => 5, 'total_amount' => 500,
            ])->assertOk()->assertJsonPath('success', true);
            $this->assertDatabaseHas('ride_completion_work', ['lead_id' => $lead->id, 'actor_id' => $actor->id]);
        }
    }

    /** @dataProvider refundPositions */
    public function test_restoration_keeps_refund_queues_badges_and_cases_unchanged(int $due, int $sent): void
    {
        [$actor, $lead, $ride, $voucher] = $this->fixture('Queue restoration QA', 5, 500);
        $cancelled = $this->append($lead, $actor, 2, now()->subDay());
        $refund = LeadRefund::create([
            'id' => Str::uuid(), 'lead_followup_id' => $cancelled->id, 'original_amount' => 500,
            'refund_amount' => $due, 'refund_reason' => 'Synthetic cancellation', 'status' => $due === $sent ? 2 : 1,
            'refund_invoice_id' => 'QA-REF-'.Str::random(8),
        ]);
        $settlement = CustomerRefundSettlement::create([
            'id' => Str::uuid(), 'lead_id' => $lead->id, 'lead_followup_id' => $cancelled->id, 'lead_refund_id' => $refund->id,
            'approved_paid' => 500, 'cancellation_amount' => 500 - $due, 'refund_due' => $due, 'reason' => 'Synthetic cancellation',
            'assessed_by' => $actor->id, 'assessed_at' => now()->subDay(),
        ]);
        $records = [$refund, $settlement, $voucher];
        if ($sent) {
            $records[] = CustomerRefundTransaction::create([
                'id' => Str::uuid(), 'request_id' => Str::uuid(), 'settlement_id' => $settlement->id, 'amount' => $sent,
                'refund_type' => 'Bank Transfer', 'refund_date' => now()->subDay(), 'refund_proof' => 'proof.pdf',
                'remarks' => 'Synthetic transaction reference', 'created_by' => $actor->id,
            ]);
        }
        $vendor = Vendor::where('email', 'invoice-vendor@wave1.invalid')->sole();
        $vendorBooking = LeadVendorPayment::create([
            'id' => Str::uuid(), 'lead_id' => $lead->id, 'voucher_id' => $voucher->id, 'vendor_id' => $vendor->id,
            'total_service_amount' => 500, 'total_vendor_service_amount' => 300, 'payment_status' => 1,
        ]);
        $records[] = $vendorBooking;
        $records[] = VendorPayment::create([
            'lead_vendor_payment_id' => $vendorBooking->id, 'payment_method' => 'Bank Transfer',
            'paid_amount' => 300, 'paid_date' => now()->subDays(2), 'status' => 1,
        ]);
        $records[] = VendorRefund::create([
            'lead_id' => $lead->id, 'lead_vendor_payment_id' => $vendorBooking->id,
            'vendor_id' => $vendor->id, 'ride_id' => $ride->id, 'refund_amount' => $sent,
            'status' => $due === $sent ? VendorRefund::STATUS_COMPLETED : VendorRefund::STATUS_PENDING,
            'no_refund_required' => $due === 0, 'created_by' => $actor->id,
        ]);
        foreach ([OperationCase::TYPE_REVIEW, OperationCase::TYPE_VENDOR_FOLLOWUP, OperationCase::TYPE_RESCHEDULE, OperationCase::TYPE_CANCELLED] as $type) {
            $records[] = OperationCase::create([
                'lead_id' => $lead->id, 'type' => $type, 'created_by' => $actor->id,
                'status' => OperationCase::STATUS_COMPLETED, 'opened_at' => now()->subDays(2), 'completed_at' => now()->subDay(),
            ]);
        }
        $this->actingAs($actor);
        $snapshot = fn () => array_map(fn ($row) => $row->fresh()->getAttributes(), $records);
        $counters = function () use ($actor) {
            $badges = new SidebarPendingCounts();
            return [
                $badges->countFor($actor, 'customer_refund'), $badges->countFor($actor, 'vendor_refund'),
                $badges->countFor($actor, 'account_vendor_refund'), app(RefundSummaryService::class)->summary(),
            ];
        };
        $customerQueue = route('admin.refunds.index', [
            'followup_id' => (string) $cancelled->id, 'refund_status' => $due === $sent ? 'completed' : 'pending',
        ]);
        $vendorQueue = route('admin.operations.vendor-refunds.index', ['customer' => $lead->client->name, 'per_page' => 100]);
        $customerRow = fn () => collect($this->get($customerQueue)->assertOk()->viewData('refundsData'))
            ->firstWhere('refund_id', (string) $refund->id);
        $vendorRow = fn () => collect($this->get($vendorQueue)->assertOk()->viewData('vendorRefunds')->items())
            ->firstWhere('id', (string) $vendorBooking->id);
        $before = $snapshot();
        $beforeCounters = $counters();
        $beforeCustomer = $customerRow();
        $beforeVendor = $vendorRow();
        if ($due > $sent) {
            $this->assertNotNull($beforeCustomer);
            $this->assertNotNull($beforeVendor);
            $this->assertEquals($due - $sent, $beforeCustomer['refund_outstanding']);
        }
        $this->postJson(route('admin.leads.follow-up.store', $lead), ['status' => 5, 'notes' => 'Restore refund fixture'])->assertOk();

        $this->assertSame($before, $snapshot());
        $this->assertEquals($beforeCounters, $counters());
        // Only the read-only flag of the queue action follows the restored ride status.
        $afterCustomer = $customerRow();
        if ($due > $sent) {
            $this->assertFalse($beforeCustomer['ride_completed']);
            $this->assertTrue($afterCustomer['ride_completed']);
            unset($beforeCustomer['ride_completed'], $afterCustomer['ride_completed']);
        }
        $this->assertEquals($beforeCustomer, $afterCustomer);
        $this->assertEquals($beforeVendor, $vendorRow());
        $this->assertSame(4, OperationCase::where('lead_id', $lead->id)->count());
        $this->assertDatabaseMissing('ride_completion_work', ['lead_id' => $lead->id]);
        $this->getJson(route('admin.rides.customer-refund.two-step.show', $ride))->assertOk()
            ->assertJsonPath('settlement.remaining', number_format($due - $sent, 2, '.', ''))
            ->assertJsonPath('read_only', true);
        $this->getJson(route('admin.rides.ride-status.details', $ride))->assertOk()
            ->assertJsonPath('vendor_refunds.0.has_refund_history', true);
    }

    public static function refundPositions(): array
    {
        return ['pending' => [400, 0], 'partial' => [400, 100], 'fully refunded' => [400, 400], 'no refund required' => [0, 0]];
    }
}
