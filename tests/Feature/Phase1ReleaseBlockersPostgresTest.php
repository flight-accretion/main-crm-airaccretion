<?php
namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadRide, OperationsLeadAssignment, PaymentAuditTrail, User, UserType, Voucher};
use App\Services\LeadStatusTransitionService;
use App\Services\Operations\{OperationsCallDashboardService, OperationsLeadAssignmentService, OperationsLeadEligibilityService};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Phase 1 release blockers (final-release audit):
 *  LS-01  inbound customer activity on an automated lead records Active (baseline rule);
 *  ST-01  T-088: Sales sees Sales/Close Follow-up only after an approved payment;
 *  OPS-01 an approved paid booking stays eligible for Operations handling;
 *  RS-01  a paid booking whose later installment is rejected stays in Ride Status.
 * Isolated QA PostgreSQL only; every test rolls back.
 */
class Phase1ReleaseBlockersPostgresTest extends IsolatedWave2PostgresTestCase
{
    private const BASE_LEAD = '2ca80782-2a45-47cf-88ce-9b568610a38d';

    protected function setUp(): void
    {
        parent::setUp();
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path)) (require $path)->up();
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
    }

    private function user(string $role): User
    {
        // Missing seed roles are created inside the rolled-back test transaction.
        $type = UserType::where('user_type', $role)->first()
            ?? UserType::forceCreate(['id' => (string) Str::uuid(), 'user_type' => $role, 'status' => 1]);
        return User::create(['id' => (string) Str::uuid(), 'name' => 'Phase1 '.$role,
            'email' => 'phase1-'.Str::random(10).'@wave1.invalid', 'password' => bcrypt('x'),
            'user_type_id' => $type->id, 'status' => 1]);
    }

    /** Copy of the QA base lead with no follow-ups. */
    private function lead(?string $representativeId = null): Lead
    {
        $lead = Lead::findOrFail(self::BASE_LEAD)->replicate();
        $lead->id = (string) Str::uuid();
        $lead->representative_user_id = $representativeId;
        $lead->saveQuietly();
        return $lead->fresh();
    }

    private function followup(Lead $lead, int $status, int $minutesAgo, array $extra = []): LeadFollowup
    {
        $f = LeadFollowup::where('lead_id', self::BASE_LEAD)->firstOrFail()->replicate();
        $f->forceFill($extra + ['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => $status,
            'received_amount' => null, 'file' => null, 'parent_followup_id' => null,
            'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo)])->saveQuietly();
        return $f;
    }

    private function payment(LeadFollowup $submit, int $paymentStatus, float $amount): PaymentAuditTrail
    {
        $audit = new PaymentAuditTrail();
        $audit->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $submit->id, 'paid_amount' => $amount,
            'payment_status' => $paymentStatus, 'paid_date' => now()->toDateString(), 'payment_method' => 'Bank Transfer',
            'created_by' => auth()->id()])->saveQuietly();
        return $audit;
    }

    /**
     * Booking: payment submission (3/4) approved by Accounts (child follow-up 8),
     * then optional later follow-ups; optional voucher and upcoming ride.
     */
    private function approvedBooking(array $later = [], ?string $rep = null, bool $voucherAndRide = true): Lead
    {
        $lead = $this->lead($rep);
        $submit = $this->followup($lead, 4, 300, ['total_amount' => 28000, 'pricing_revision' => true, 'received_amount' => 10000]);
        $this->payment($submit, PaymentAuditTrail::STATUS_APPROVED, 10000);
        $this->followup($lead, 8, 240, ['parent_followup_id' => $submit->id, 'total_amount' => 28000]);
        $minutes = 180;
        foreach ($later as $step) {
            if ($step === 'rejected-installment') {
                $second = $this->followup($lead, 4, $minutes, ['total_amount' => 28000, 'received_amount' => 18000]);
                $this->payment($second, PaymentAuditTrail::STATUS_REJECTED, 18000);
                $this->followup($lead, 9, $minutes - 5, ['parent_followup_id' => $second->id, 'total_amount' => 28000]);
            } else {
                $this->followup($lead, (int) $step, $minutes);
            }
            $minutes -= 20;
        }
        if ($voucherAndRide) $this->voucherAndRide($lead);
        return $lead->fresh();
    }

    private function voucherAndRide(Lead $lead): void
    {
        Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'operation_team_user_id' => auth()->id(), 'status' => 1]);
        LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'Mumbai', 'to_place' => 'Pune',
            'from_date' => now()->addDays(3)->setTime(9, 0), 'to_date' => now()->addDays(3)->setTime(10, 0), 'is_tba' => false]);
    }

    private function rideStatusLeadIds(): \Illuminate\Support\Collection
    {
        $paginator = $this->get(route('admin.rides.ride-status', ['per_page' => 1000]))->assertOk()->viewData('rideStatusPaginator');
        return collect($paginator->items())->pluck('lead_id')->map(fn ($id) => (string) $id);
    }

    // ---------------------------------------------------------------- LS-01

    public function test_inbound_customer_activity_on_new_automated_lead_is_active_whether_assigned_or_queued(): void
    {
        $service = app(LeadStatusTransitionService::class);
        $queued = $this->lead(null);
        $assigned = $this->lead($this->user(UserType::SALES_EXECUTIVE)->id);

        $this->assertSame(LeadFollowup::STATUS_ACTIVE, $service->statusForIncomingActivity($queued));
        $this->assertSame(LeadFollowup::STATUS_ACTIVE, $service->statusForIncomingActivity($assigned));
    }

    public function test_initiated_lead_moves_to_active_on_customer_activity_and_creation_paths_stay_initiated(): void
    {
        $service = app(LeadStatusTransitionService::class);
        $lead = $this->lead(null);
        $this->followup($lead, LeadFollowup::STATUS_INITIATED, 30);

        // Customer activity moves Initiated -> Active.
        $this->assertSame(LeadFollowup::STATUS_ACTIVE, $service->statusForIncomingActivity($lead));
        // A system assignment/transfer note is not customer activity: unassigned stays Initiated.
        $this->assertSame(LeadFollowup::STATUS_INITIATED, $service->statusForAssignmentNote($lead));
    }

    public function test_inbound_activity_never_overwrites_paid_or_terminal_business_status(): void
    {
        $service = app(LeadStatusTransitionService::class);
        $paid = $this->approvedBooking([], null, false);
        $cancelled = $this->lead(null);
        $this->followup($cancelled, LeadFollowup::STATUS_CANCELLED, 30);

        $this->assertSame(LeadFollowup::STATUS_SALES_FOLLOW_UP, $service->statusForIncomingActivity($paid));
        $this->assertSame(LeadFollowup::STATUS_APPROVED, $service->displayedBusinessStatus($paid));
        $this->expectException(\LogicException::class);
        $service->statusForIncomingActivity($cancelled);
    }

    // ---------------------------------------------------------------- Cancellation history vs current status

    public function test_reopened_lead_is_not_treated_as_permanently_cancelled(): void
    {
        $service = app(LeadStatusTransitionService::class);
        $sales = $this->user(UserType::SALES_EXECUTIVE);
        $lead = $this->lead($sales->id);
        $this->followup($lead, LeadFollowup::STATUS_ACTIVE, 90);
        $this->followup($lead, LeadFollowup::STATUS_CANCELLED, 60);
        $this->followup($lead, LeadFollowup::STATUS_ACTIVE, 30, ['followed_by' => (string) $sales->id]); // legitimately reopened

        $this->assertFalse($service->isTerminalForInbound($lead));
        $this->assertSame(LeadFollowup::STATUS_ACTIVE, $service->statusForIncomingActivity($lead));

        $phone = (string) $lead->client->contact_number;
        $found = app(\App\Services\ActiveLeadService::class)->findByPhone($phone);
        $this->assertNotNull($found, 'A reopened lead must keep receiving the customer conversation (no duplicate lead).');
        $this->assertSame((string) $lead->id, (string) $found->id);
    }

    public function test_current_cancellation_and_any_ride_completion_stay_terminal_for_inbound(): void
    {
        $service = app(LeadStatusTransitionService::class);

        $cancelled = $this->lead(null);
        $this->followup($cancelled, LeadFollowup::STATUS_ACTIVE, 60);
        $this->followup($cancelled, LeadFollowup::STATUS_CANCELLED, 30);
        $this->followup($cancelled, LeadFollowup::STATUS_SALES_FOLLOW_UP, 10); // activity entry does not reopen
        $this->assertTrue($service->isTerminalForInbound($cancelled));

        // Ride completion is permanent, even if a later status row exists in history.
        $completed = $this->approvedBooking([5, 1], null, false);
        $this->assertTrue($service->isTerminalForInbound($completed));
        $this->expectException(\LogicException::class);
        $service->statusForIncomingActivity($completed);
    }

    // ---------------------------------------------------------------- ST-01 / T-088

    public function test_sales_user_gets_sales_and_close_follow_up_only_after_approved_payment(): void
    {
        $sales = $this->user(UserType::SALES_EXECUTIVE);
        $service = app(LeadStatusTransitionService::class);
        $unpaid = $this->lead($sales->id);
        $this->followup($unpaid, LeadFollowup::STATUS_ACTIVE, 30);
        $paid = $this->approvedBooking([], $sales->id, false);

        $unpaidAllowed = $service->allowedManualStatuses($unpaid, $sales);
        $this->assertNotContains(LeadFollowup::STATUS_SALES_FOLLOW_UP, $unpaidAllowed);
        $this->assertNotContains(LeadFollowup::STATUS_CLOSE_FOLLOW_UP, $unpaidAllowed);
        // Existing unpaid Sales actions are kept.
        foreach ([1, 2, 3, 4] as $status) $this->assertContains($status, $unpaidAllowed);

        $paidAllowed = $service->allowedManualStatuses($paid, $sales);
        $this->assertSame([3, 4, 10, 11], $paidAllowed);
    }

    public function test_sales_user_cannot_post_sales_or_close_follow_up_on_unpaid_lead(): void
    {
        $sales = $this->user(UserType::SALES_EXECUTIVE);
        $service = app(LeadStatusTransitionService::class);
        $unpaid = $this->lead($sales->id);
        $this->followup($unpaid, LeadFollowup::STATUS_ACTIVE, 30);

        foreach ([LeadFollowup::STATUS_SALES_FOLLOW_UP, LeadFollowup::STATUS_CLOSE_FOLLOW_UP] as $status) {
            try {
                $service->assertManualTransition($unpaid, $sales, $status, 'Closing remark', now()->addDay());
                $this->fail("Sales status {$status} must be refused on an unpaid lead.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->errors());
                $this->assertStringContainsString('approved payment', $e->errors()['status'][0]);
            }
        }

        $paid = $this->approvedBooking([], $sales->id, false);
        $service->assertManualTransition($paid, $sales, LeadFollowup::STATUS_CLOSE_FOLLOW_UP, 'Closing remark', null);
        $service->assertManualTransition($paid, $sales, LeadFollowup::STATUS_SALES_FOLLOW_UP, null, now()->addDay());
        $this->addToAssertionCount(2);
    }

    public function test_sales_follow_up_post_on_unpaid_lead_is_rejected_over_http_and_writes_nothing(): void
    {
        $sales = $this->user(UserType::SALES_EXECUTIVE);
        $unpaid = $this->lead($sales->id);
        $this->followup($unpaid, LeadFollowup::STATUS_ACTIVE, 30);
        $before = LeadFollowup::where('lead_id', $unpaid->id)->count();

        $response = $this->actingAs($sales)->from(route('admin.leads.follow-up.create', $unpaid->id))
            ->post(route('admin.leads.follow-up.store', $unpaid->id), [
                'status' => LeadFollowup::STATUS_SALES_FOLLOW_UP,
                'notes' => 'Phase 1 regression',
                'next_followup_date' => now()->addDay()->format('Y-m-d\TH:i'),
                'pricing_action' => 'preserve',
            ]);

        $response->assertSessionHasErrors('status');
        $this->assertSame($before, LeadFollowup::where('lead_id', $unpaid->id)->count());
    }

    public function test_add_follow_up_dropdown_hides_sales_and_close_follow_up_for_sales_on_unpaid_lead(): void
    {
        $sales = $this->user(UserType::SALES_EXECUTIVE);
        $unpaid = $this->lead($sales->id);
        $this->followup($unpaid, LeadFollowup::STATUS_ACTIVE, 30);

        $response = $this->actingAs($sales)->get(route('admin.leads.follow-up.create', $unpaid->id))->assertOk();
        $options = $response->viewData('allowedStatusOptions');
        $this->assertNotContains(LeadFollowup::STATUS_SALES_FOLLOW_UP, $options);
        $this->assertNotContains(LeadFollowup::STATUS_CLOSE_FOLLOW_UP, $options);
        $html = $response->getContent();
        $this->assertDoesNotMatchRegularExpression('/<option\s+value="10"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option\s+value="11"/', $html);
    }

    public function test_super_admin_can_select_completion_and_completed_ride_protection_remains_in_force(): void
    {
        $admin = User::where('email', 'super-admin@wave1.invalid')->firstOrFail();
        $sales = $this->user(UserType::SALES_EXECUTIVE);
        $service = app(LeadStatusTransitionService::class);
        $unpaid = $this->lead($sales->id);
        $this->followup($unpaid, LeadFollowup::STATUS_ACTIVE, 30);

        $adminAllowed = $service->allowedManualStatuses($unpaid, $admin);
        $this->assertContains(LeadFollowup::STATUS_SALES_FOLLOW_UP, $adminAllowed);
        $this->assertContains(LeadFollowup::STATUS_CLOSE_FOLLOW_UP, $adminAllowed);
        $this->assertContains(LeadFollowup::STATUS_RIDE_COMPLETED, $adminAllowed);
        $this->assertNotContains(LeadFollowup::STATUS_RIDE_COMPLETED,
            $service->allowedManualStatuses($unpaid, $this->user(UserType::ADMIN)));
        $this->assertNotContains(LeadFollowup::STATUS_RIDE_COMPLETED, $service->allowedManualStatuses($unpaid, $sales));

        $completed = $this->approvedBooking([5], $sales->id, false);
        $this->assertSame([10, 11], $service->allowedManualStatuses($completed, $sales));
        $this->assertSame(
        array_keys(LeadFollowup::statusLabels()),
        $service->allowedManualStatuses($completed, $admin)
       );

        $legacyCompleted = $this->lead($sales->id);
        $this->followup($legacyCompleted, LeadFollowup::STATUS_RIDE_COMPLETED, 30);
        $this->assertSame([], $service->allowedManualStatuses($legacyCompleted, $sales));
        $this->assertSame(
        array_keys(LeadFollowup::statusLabels()),
        $service->allowedManualStatuses($legacyCompleted, $admin)
        );
        $before = $legacyCompleted->leadFollowups()->count();
        $url = route('admin.leads.follow-up.store', $legacyCompleted->id);
        foreach (LeadFollowup::FOLLOWUP_ONLY_STATUSES as $status) {
            $this->actingAs($sales)->postJson($url, [
                'status' => $status, 'notes' => 'QA closing note',
                'next_followup_date' => now()->addDay()->format('Y-m-d H:i'),
                'pricing_action' => 'preserve',
            ])->assertUnprocessable()->assertJson([
                'success' => false,
                'message' => 'Sales Follow-up and Close Follow-up are available only on leads with an approved payment.',
            ]);
        }
        $this->assertSame($before, $legacyCompleted->leadFollowups()->count());
        $this->postJson($url, ['status' => 'keep', 'notes' => 'QA note only', 'pricing_action' => 'preserve'])
            ->assertOk();
        $this->assertSame($before + 1, $legacyCompleted->leadFollowups()->count());
        $this->assertSame(LeadFollowup::STATUS_RIDE_COMPLETED, $service->displayedBusinessStatus($legacyCompleted));
    }


public function test_super_admin_completed_status_correction_requires_reason_and_other_roles_remain_locked(): void
{
    $admin = User::where('email', 'super-admin@wave1.invalid')->firstOrFail();
    $sales = $this->user(UserType::SALES_EXECUTIVE);
    $otherAdmin = $this->user(UserType::ADMIN);
    $lead = $this->lead($sales->id);

    $this->followup(
        $lead,
        LeadFollowup::STATUS_RIDE_COMPLETED,
        30
    );

    $service = app(LeadStatusTransitionService::class);

    $this->assertSame(
        array_keys(LeadFollowup::statusLabels()),
        $service->allowedManualStatuses($lead, $admin)
    );

    $this->assertSame(
        LeadFollowup::FOLLOWUP_ONLY_STATUSES,
        $service->allowedManualStatuses($lead, $otherAdmin)
    );

    foreach ([
        LeadFollowup::STATUS_ACTIVE,
        LeadFollowup::STATUS_CANCELLED,
        LeadFollowup::STATUS_APPROVED,
        LeadFollowup::STATUS_RESCHEDULED,
    ] as $status) {

        $service->assertManualTransition(
            $lead,
            $admin,
            $status,
            'Super Admin historical correction',
            null
        );

        $this->addToAssertionCount(1);

        try {
            $service->assertManualTransition(
                $lead,
                $admin,
                $status,
                '',
                null
            );

            $this->fail(
                'Super Admin correction must require a reason.'
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('notes', $e->errors());
        }

        try {
            $service->assertManualTransition(
                $lead,
                $otherAdmin,
                $status,
                'Unauthorized',
                null
            );

            $this->fail(
                'Non-Super Admin must remain locked after completion.'
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
    }

    $this->assertTrue($service->isTerminalForInbound($lead));
}

    // ---------------------------------------------------------------- OPS-01 / RS-01

    public function test_approved_paid_booking_is_eligible_for_operations_assignment_and_dashboard(): void
    {
        $eligibility = app(OperationsLeadEligibilityService::class);
        $approved = $this->approvedBooking([10]);
        $this->assertSame(LeadFollowup::STATUS_APPROVED, app(LeadStatusTransitionService::class)->displayedBusinessStatus($approved));

        $this->assertTrue($eligibility->isEligible($approved));
        $query = Lead::query()->whereKey($approved->id);
        $eligibility->applyEligibleLeadConstraint($query);
        $this->assertSame(1, $query->count());

        $ops = $this->user(UserType::OPERATIONS_EXECUTIVE);
        $assignment = app(OperationsLeadAssignmentService::class)->assign($approved, $ops, auth()->user());
        $this->assertInstanceOf(OperationsLeadAssignment::class, $assignment);

        // An Operations follow-up on the booking (followed_by is varchar, users.id is uuid on PostgreSQL).
        $this->followup($approved, LeadFollowup::STATUS_SALES_FOLLOW_UP, 5, ['followed_by' => (string) $ops->id, 'followup_note' => 'Ops call note']);

        $rows = collect(app(OperationsCallDashboardService::class)->rows($ops->load('userType')));
        $row = $rows->first(fn ($row) => (string) $row['lead']->id === (string) $approved->id);
        $this->assertNotNull($row, 'Approved booking must appear on the assigned Operations user dashboard.');
        $this->assertSame($ops->name, $row['last_handled_by']);
        $this->assertSame('Ops call note', $row['last_summary']);

        $this->actingAs($ops)->get(route('admin.operations.customer-calls.index'))->assertOk();
    }

    public function test_paid_booking_with_rejected_later_installment_stays_visible_and_eligible(): void
    {
        $eligibility = app(OperationsLeadEligibilityService::class);
        $booking = $this->approvedBooking(['rejected-installment']);
        $this->assertSame(LeadFollowup::STATUS_REJECTED, app(LeadStatusTransitionService::class)->displayedBusinessStatus($booking));

        $this->assertTrue($this->rideStatusLeadIds()->contains((string) $booking->id));
        $this->assertTrue($eligibility->isEligible($booking));
        $query = Lead::query()->whereKey($booking->id);
        $eligibility->applyEligibleLeadConstraint($query);
        $this->assertSame(1, $query->count());
    }

    public function test_unpaid_rejected_and_cancelled_bookings_stay_excluded(): void
    {
        $eligibility = app(OperationsLeadEligibilityService::class);

        // Only payment ever submitted was rejected: not a booking.
        $rejectedOnly = $this->lead(null);
        $submit = $this->followup($rejectedOnly, 3, 120, ['total_amount' => 28000, 'pricing_revision' => true, 'received_amount' => 28000]);
        $this->payment($submit, PaymentAuditTrail::STATUS_REJECTED, 28000);
        $this->followup($rejectedOnly, 9, 100, ['parent_followup_id' => $submit->id]);
        $this->voucherAndRide($rejectedOnly);

        $cancelled = $this->approvedBooking([2, 10]);

        $ids = $this->rideStatusLeadIds();
        $this->assertFalse($ids->contains((string) $rejectedOnly->id));
        $this->assertTrue($ids->contains((string) $cancelled->id)); // existing cancelled presence kept
        $this->assertFalse($eligibility->isEligible($rejectedOnly));
        $this->assertFalse($eligibility->isEligible($cancelled));

        $query = Lead::query()->whereIn('leads.id', [$rejectedOnly->id, $cancelled->id]);
        $eligibility->applyEligibleLeadConstraint($query);
        $this->assertSame(0, $query->count());
    }
}
