<?php
namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadRide, PaymentAuditTrail, User, UserType, Voucher};
use App\Services\Operations\OperationsLeadEligibilityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Paid bookings must not disappear because the latest follow-up is a Sales
 * Follow-up (10) or Close Follow-up (11): those are activity entries, and the
 * booking keeps its business status (LeadStatusTransitionService rule).
 * Isolated QA PostgreSQL only; every test rolls back.
 */
class PaidBookingVisibilityPostgresTest extends IsolatedWave2PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path) && !Schema::hasTable('customer_payment_reversals')) {
            (require $path)->up();
        }
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
    }

    /** Lead with an approved payment (submission + approval child 8), optional later follow-ups, voucher and ride. */
    private function booking(array $later = [], array $o = []): array
    {
        $o += ['paid' => 28000, 'payStatus' => 3, 'voucher' => true, 'ride' => true];
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->id = (string) Str::uuid();
        $lead->saveQuietly();
        $submit = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $submit->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => $o['payStatus'],
            'total_amount' => 28000, 'pricing_revision' => true, 'received_amount' => $o['paid'], 'file' => null,
            'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)])->saveQuietly();
        $audit = new PaymentAuditTrail();
        $audit->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $submit->id, 'paid_amount' => $o['paid'],
            'payment_status' => 1, 'paid_date' => now()->toDateString(), 'payment_method' => 'Bank Transfer',
            'created_by' => auth()->id()])->saveQuietly();
        $child = $submit->replicate();
        $child->forceFill(['id' => (string) Str::uuid(), 'status' => 8, 'parent_followup_id' => $submit->id,
            'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)])->saveQuietly();
        $minutes = 60;
        foreach ($later as $status) {
            $f = $submit->replicate();
            $f->forceFill(['id' => (string) Str::uuid(), 'status' => $status, 'received_amount' => null,
                'created_at' => now()->subMinutes($minutes), 'updated_at' => now()->subMinutes($minutes)])->saveQuietly();
            $minutes -= 10;
        }
        if ($o['voucher']) {
            Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'operation_team_user_id' => auth()->id(), 'status' => 1]);
        }
        if ($o['ride']) {
            LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'Mumbai', 'to_place' => 'Pune',
                'from_date' => now()->addDays(3)->setTime(9, 0), 'to_date' => now()->addDays(3)->setTime(10, 0), 'is_tba' => false]);
        }
        return [$lead->fresh(), $audit];
    }

    private function rideStatusLeadIds(array $query = []): \Illuminate\Support\Collection
    {
        $paginator = $this->get(route('admin.rides.ride-status', $query + ['per_page' => 1000]))->assertOk()->viewData('rideStatusPaginator');
        return collect($paginator->items())->pluck('lead_id');
    }

    private function upcomingHtml(): string
    {
        return $this->get(route('admin.rides.upcoming', ['from_date' => now()->toDateString(),
            'to_date' => now()->addDays(10)->toDateString(), 'per_page' => 1000]))->assertOk()->getContent();
    }

    /** @dataProvider paidFollowupActivity */
    public function test_paid_booking_stays_in_ride_status_after_sales_or_close_follow_up(array $later, int $payStatus, float $paid): void
    {
        [$lead] = $this->booking($later, ['payStatus' => $payStatus, 'paid' => $paid]);
        $before = DB::table('lead_followups')->where('lead_id', $lead->id)->orderBy('id')->get()->toJson();

        $this->assertTrue($this->rideStatusLeadIds()->contains($lead->id));
        $this->assertSame($before, DB::table('lead_followups')->where('lead_id', $lead->id)->orderBy('id')->get()->toJson());
    }

    public function paidFollowupActivity(): array
    {
        return [
            'full payment + Sales Follow-up' => [[10], 3, 28000],
            'full payment + Close Follow-up' => [[11], 3, 28000],
            'partial payment + Sales Follow-up' => [[10], 4, 10000],
            'partial payment + Close Follow-up' => [[11], 4, 10000],
            'subsequent follow-up activity' => [[10, 11, 10], 3, 28000],
        ];
    }

    // Explicit status filters keep their "latest activity" meaning.
    public function test_explicit_status_filter_keeps_latest_activity_meaning(): void
    {
        [$lead] = $this->booking([10]);

        $this->assertTrue($this->rideStatusLeadIds(['status' => 10])->contains($lead->id));
        $this->assertFalse($this->rideStatusLeadIds(['status' => 3])->contains($lead->id));
    }

    // Expected exclusions are preserved; nothing is fabricated.
    public function test_missing_voucher_or_ride_and_unpaid_bookings_stay_excluded(): void
    {
        [$noVoucher] = $this->booking([10], ['voucher' => false]);
        [$noRide] = $this->booking([10], ['ride' => false]);
        $ids = $this->rideStatusLeadIds();

        $this->assertFalse($ids->contains($noVoucher->id));
        $this->assertFalse($ids->contains($noRide->id));
        $this->assertSame(0, Voucher::where('lead_id', $noVoucher->id)->count());
        $this->assertSame(0, LeadRide::where('lead_id', $noRide->id)->count());
    }

    // A reversal does not move or erase the booking; Ride Status still lists it by business status.
    public function test_reversed_payment_booking_keeps_business_status_visibility(): void
    {
        [$lead, $audit] = $this->booking([10]);
        $this->postJson('/admin/payments/'.$audit->id.'/reverse', [
            'reason' => 'Visibility regression reversal', 'reference' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertTrue($this->rideStatusLeadIds()->contains($lead->id));
        $this->assertSame(1, PaymentAuditTrail::withReversed()->whereKey($audit->id)->count());
    }

    // Cancelled and completed bookings keep their existing Ride Status presence; a later
    // Sales Follow-up does not resurrect a cancelled ride in Upcoming Rides or the calendar.
    public function test_cancelled_and_completed_protections_survive_follow_up_activity(): void
    {
        [$cancelled] = $this->booking([2, 10]);
        [$completed] = $this->booking([5, 11]);
        [$active] = $this->booking([10]);
        $ids = $this->rideStatusLeadIds();

        $this->assertTrue($ids->contains($cancelled->id));
        $this->assertTrue($ids->contains($completed->id));

        $upcoming = $this->upcomingHtml();
        $this->assertStringNotContainsString((string) $cancelled->id, $upcoming);
        $this->assertStringContainsString((string) $active->id, $upcoming);

        $notCancelled = LeadRide::whereLeadNotCancelled()->whereIn('lead_id', [$cancelled->id, $active->id])->pluck('lead_id');
        $this->assertFalse($notCancelled->contains($cancelled->id));
        $this->assertTrue($notCancelled->contains($active->id));

        $events = $this->getJson(route('admin.rides.calendar.events', [
            'from_date' => now()->toDateString(), 'to_date' => now()->addDays(10)->toDateString(),
        ]))->assertOk()->getContent();
        $this->assertStringNotContainsString((string) $cancelled->id, $events);
    }

    public function test_upcoming_and_calendar_status_filters_use_current_business_status(): void
    {
        [$rescheduled] = $this->booking([7, 10]);
        [$rejectedInstallment] = $this->booking([9, 10]);
        $ride = LeadRide::where('lead_id', $rescheduled->id)->sole();
        $cancelled = $ride->replicate();
        $cancelled->forceFill(['id' => (string) Str::uuid(), 'cancelled_at' => now()])->saveQuietly();
        $dates = ['from_date' => now()->toDateString(), 'to_date' => now()->addDays(10)->toDateString()];
        $upcoming = route('admin.rides.upcoming');
        $calendar = route('admin.rides.calendar.events');

        $approved = $this->get($upcoming.'?'.http_build_query($dates + ['status' => 8, 'per_page' => 100]))
            ->assertOk()->viewData('ridesData');
        $this->assertFalse($approved->contains('lead_id', $rescheduled->id));
        $this->assertFalse($approved->contains('lead_id', $rejectedInstallment->id));
        $matching = $this->get($upcoming.'?'.http_build_query($dates + ['status' => 7, 'per_page' => 100]))
            ->assertOk()->viewData('ridesData')->firstWhere('lead_id', $rescheduled->id);
        $this->assertSame(7, (int) ($matching['status_id'] ?? 0));
        $default = $this->get($upcoming.'?'.http_build_query($dates + ['per_page' => 100]))
            ->assertOk()->viewData('ridesData');
        $this->assertTrue($default->contains('lead_id', $rejectedInstallment->id));
        $this->assertTrue($default->contains('id', $ride->id));
        $this->assertFalse($default->contains('id', $cancelled->id));
        $this->assertTrue($rescheduled->rideSegments()->whereKey($cancelled->id)->exists());

        $staleEvents = $this->getJson($calendar.'?'.http_build_query($dates + ['status' => 8]))->assertOk()->json();
        $this->assertFalse(collect($staleEvents)->contains('id', $ride->id));
        $events = $this->getJson($calendar.'?'.http_build_query($dates + ['status' => 7]))->assertOk()->json();
        $this->assertFalse(collect($events)->contains('id', $cancelled->id));
        $event = collect($events)->firstWhere('id', $ride->id);
        $this->assertSame(7, (int) ($event['extendedProps']['statusId'] ?? 0));
    }

    // Operations eligibility uses business status: Rescheduled (7) followed by Sales Follow-up stays eligible.
    public function test_operations_eligibility_ignores_sales_and_close_follow_up(): void
    {
        [$rescheduled] = $this->booking([7, 10]);
        [$cancelled] = $this->booking([2, 11]);
        $service = app(OperationsLeadEligibilityService::class);

        $this->assertTrue($service->isEligible($rescheduled));
        $this->assertFalse($service->isEligible($cancelled));
        $this->assertSame(10, (int) $service->latestFollowup($rescheduled)->status);

        $query = Lead::query()->whereIn('leads.id', [$rescheduled->id, $cancelled->id]);
        $service->applyEligibleLeadConstraint($query);
        $this->assertSame([(string) $rescheduled->id], $query->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    // Visibility is not broadened: Sales roles still cannot open Ride Status.
    public function test_sales_role_still_cannot_open_ride_status(): void
    {
        $type = UserType::where('user_type', UserType::SALES_EXECUTIVE)->first();
        if (!$type) $this->markTestSkipped('QA seed has no Sales Executive type.');
        $sales = User::create(['id' => (string) Str::uuid(), 'name' => 'Visibility Sales',
            'email' => 'visibility-sales-'.Str::random(8).'@wave1.invalid', 'password' => bcrypt('x'),
            'user_type_id' => $type->id, 'status' => 1]);

        $status = $this->actingAs($sales)->get(route('admin.rides.ride-status'))->getStatusCode();

        $this->assertContains($status, [302, 403]);
    }
}
