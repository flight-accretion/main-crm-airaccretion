<?php

namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadRide, PaymentAuditTrail, User, UserType, Voucher};
use App\Services\AirpointsIntegrationService;
use App\Services\ExceptionalOpenCases;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Approved D-05 definitions, checked per consumer and booking scenario:
 *   Total Customer Amount = latest valid booking amount (LeadFollowup::latestPricingSnapshot)
 *   Approved Customer Receipts = approved, non-reversed customer payments
 *   Customer Balance (signed) = Total - Approved;  Pending Amount = max(0, signed)
 *
 * Each consumer is checked against the metric it shows today: Sales Report and the Exceptional
 * Dashboard show the signed balance; Ride Status, Add Follow-up, Lead Tracking, Payment Review and
 * the Admin Report show the pending amount (labels left unchanged by the user's decision).
 * Set CRM_BALANCE_EVIDENCE_DIR to keep the observed values as JSON. Every test rolls back.
 */
class CustomerBalanceDefinitionsPostgresTest extends IsolatedWave2PostgresTestCase
{
    private User $admin;
    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        $reversals = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($reversals) && !DB::getSchemaBuilder()->hasTable('customer_payment_reversals')) (require $reversals)->up();
        $this->admin = User::where('email', 'super-admin@wave1.invalid')->firstOrFail();
        $type = UserType::firstOrCreate(['user_type' => UserType::SALES_EXECUTIVE], ['id' => (string) Str::uuid(), 'status' => 1]);
        $this->rep = User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Balance QA Rep', 'email' => 'balance-'.Str::random(8).'@wave1.invalid',
            'password' => bcrypt('synthetic-only'), 'status' => 1, 'user_type_id' => $type->id]);
        $this->mock(AirpointsIntegrationService::class, fn ($mock) => $mock->shouldReceive('checkRideSynced')
            ->andReturn(['success' => true, 'synced' => true, 'point_claim_id' => 91]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function freezeAt(string $moment): void
    {
        Carbon::setTestNow(Carbon::parse($moment, config('app.timezone')));
    }

    private function lead(string $name): Lead
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $client = $base->client->replicate();
        $client->forceFill(['id' => (string) Str::uuid(), 'name' => $name, 'email' => strtolower($name).'@balance-qa.invalid'])->saveQuietly();
        $lead = $base->replicate();
        $lead->forceFill(['id' => (string) Str::uuid(), 'client_id' => $client->id, 'representative_user_id' => $this->rep->id,
            'extra_service_quote' => null])->saveQuietly();
        LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'Balance Origin', 'to_place' => 'Balance Destination',
            'from_date' => Carbon::parse('2026-11-18 09:00'), 'to_date' => Carbon::parse('2026-11-18 10:00')]);
        // A voucher makes the booking an operational ride, so Ride Status lists it.
        $ops = User::where('status', 1)->whereHas('userType', fn ($q) => $q->where('user_type', UserType::OPERATIONS_MANAGER))->first();
        if (!$ops) $this->markTestSkipped('QA seed lacks an Operations user.');
        Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'operation_team_user_id' => $ops->id, 'status' => 1]);
        return $lead;
    }

    private function followup(Lead $lead, int $status, ?float $total, array $extra = []): LeadFollowup
    {
        $pricing = $total === null ? [] : ['total_amount' => $total, 'service_amount' => $total, 'discount_amount' => 0, 'pricing_revision' => true];
        return LeadFollowup::forceCreate($extra + $pricing + ['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => $status,
            'followed_by' => $this->rep->id, 'followup_note' => 'Balance QA status '.$status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function payment(LeadFollowup $followup, float $amount, int $status = PaymentAuditTrail::STATUS_APPROVED): PaymentAuditTrail
    {
        $audit = (new PaymentAuditTrail())->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
            'paid_amount' => $amount, 'payment_status' => $status, 'paid_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer', 'created_by' => $this->admin->id]);
        $audit->saveQuietly();
        // A payment follow-up records the submitted receipt, as Add Follow-up does.
        $followup->forceFill(['received_amount' => (float) $followup->received_amount + $amount])->saveQuietly();
        return $audit;
    }

    /** @return array{0: Lead, 1: float, 2: float} lead, expected total, expected approved receipts */
    private function scenario(string $kind, string $name): array
    {
        $this->freezeAt('2026-11-10 10:00:00');
        $lead = $this->lead($name);
        switch ($kind) {
            case 'unpaid':
                $this->followup($lead, LeadFollowup::STATUS_ACTIVE, 30000);
                return [$lead, 30000.0, 0.0];
            case 'partially_paid':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 30000), 10000);
                return [$lead, 30000.0, 10000.0];
            case 'fully_paid_in_installments':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 30000), 10000);
                $this->freezeAt('2026-11-12 10:00:00');
                $this->payment($this->followup($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 30000), 20000);
                return [$lead, 30000.0, 30000.0];
            case 'overpaid':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 30000), 10000);
                $this->freezeAt('2026-11-12 10:00:00');
                $this->payment($this->followup($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 30000), 25000);
                return [$lead, 30000.0, 35000.0];
            case 'awaiting_approval':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 30000), 10000);
                $this->freezeAt('2026-11-12 10:00:00');
                $submitted = $this->followup($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 30000);
                $this->payment($submitted, 20000, PaymentAuditTrail::STATUS_FULL_PAYMENT_RECEIVED_SUBMITTED);
                return [$lead, 30000.0, 10000.0];
            case 'revised_pricing':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 30000), 10000);
                $this->freezeAt('2026-11-12 10:00:00');
                $this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 12000);
                return [$lead, 12000.0, 10000.0];
            case 'zero_price_revision':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 30000), 10000);
                $this->freezeAt('2026-11-12 10:00:00');
                $this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 0);
                return [$lead, 0.0, 10000.0];
            case 'status_only_followup':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 30000), 30000);
                $this->freezeAt('2026-11-14 10:00:00');
                $this->followup($lead, LeadFollowup::STATUS_RESCHEDULED, null);
                return [$lead, 30000.0, 30000.0];
            case 'cancelled':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 30000), 30000);
                $this->freezeAt('2026-11-14 10:00:00');
                $this->followup($lead, LeadFollowup::STATUS_CANCELLED, null);
                return [$lead, 30000.0, 30000.0];
            case 'reversed_payment':
                $this->payment($this->followup($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 30000), 10000);
                $this->freezeAt('2026-11-12 10:00:00');
                $second = $this->payment($this->followup($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 30000), 20000);
                DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $second->id,
                    'lead_id' => $lead->id, 'amount' => 20000, 'reason' => 'Balance QA reversal', 'actor_id' => $this->admin->id,
                    'reference' => (string) Str::uuid(), 'context' => null, 'created_at' => now()]);
                return [$lead, 30000.0, 10000.0];
        }
        $this->fail('unknown scenario '.$kind);
    }

    public static function scenarios(): array
    {
        $kinds = ['unpaid', 'partially_paid', 'fully_paid_in_installments', 'overpaid', 'awaiting_approval', 'revised_pricing',
            'zero_price_revision', 'status_only_followup', 'cancelled', 'reversed_payment'];
        return array_combine($kinds, array_map(fn ($kind) => [$kind], $kinds));
    }

    private static function money($value): float
    {
        return round((float) preg_replace('/[^\d.\-]/', '', (string) $value), 2);
    }

    private function exportRow(string $url, string $name): ?array
    {
        \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder());
        $response = $this->actingAs($this->admin)->get($url);
        $this->assertSame(200, $response->getStatusCode(), $url);
        $rows = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false);
        $header = array_map(fn ($h) => trim((string) $h), array_shift($rows));
        $matches = array_values(array_filter($rows, fn ($row) => in_array($name, array_map('strval', $row), true)));
        $this->assertLessThanOrEqual(1, count($matches), 'at most one export row for '.$name);
        return $matches ? array_combine($header, array_slice(array_pad($matches[0], count($header), null), 0, count($header))) : null;
    }

    private function tableRow(string $url, string $name): ?array
    {
        $response = $this->actingAs($this->admin)->get($url);
        $response->assertOk();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $row = $xpath->query('//tr[td[contains(normalize-space(.), "'.$name.'")]]')->item(0);
        if (!$row) return null;
        $table = $xpath->query('ancestor::table[1]', $row)->item(0);
        $headers = array_map(fn ($th) => trim(preg_replace('/\s+/u', ' ', $th->textContent)), iterator_to_array($xpath->query('.//thead//th', $table)));
        $cells = array_map(fn ($td) => trim(preg_replace('/\s+/u', ' ', $td->textContent)), iterator_to_array($xpath->query('./td', $row)));
        return array_combine($headers, array_slice(array_pad($cells, count($headers), ''), 0, count($headers)));
    }

    /** @dataProvider scenarios */
    public function test_each_consumer_shows_its_defined_balance_metric(string $kind): void
    {
        $name = 'BAL-'.strtoupper(str_replace('_', '-', $kind)).'-'.Str::upper(Str::random(4));
        [$lead, $total, $approved] = $this->scenario($kind, $name);
        $this->freezeAt('2026-12-08 12:00:00');
        $signed = round($total - $approved, 2);
        $pending = max(0.0, $signed);
        $evidence = ['kind' => $kind, 'expected' => compact('total', 'approved', 'signed', 'pending')];

        // Canonical services.
        $snapshot = LeadFollowup::latestPricingSnapshot((string) $lead->id);
        $this->assertSame($total, round((float) ($snapshot->total_amount ?? 0), 2), 'latest valid booking amount');
        $effective = round((float) PaymentAuditTrail::whereIn('lead_followup_id', $lead->leadFollowups()->pluck('id'))
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)->sum('paid_amount'), 2);
        $this->assertSame($approved, $effective, 'approved, non-reversed receipts');
        $this->assertGreaterThanOrEqual(0.0, $pending);

        // Add Follow-up: Pending Amount (server value, before any JavaScript).
        $page = $this->actingAs($this->admin)->get(route('admin.leads.follow-up.create', $lead));
        $page->assertOk();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $field = $dom->getElementById('pending_amount_value');
        $this->assertNotNull($field);
        $evidence['add_followup'] = $field->getAttribute('value');
        $this->assertSame($pending, self::money($field->getAttribute('value')), 'Add Follow-up pending amount');
        $this->assertMatchesRegularExpression('/>Pending Amount<\/label>\s*<input[^>]*id="pending_amount_display"/', $page->getContent(), 'Add Follow-up label');

        // Lead Tracking: total / received / pending.
        $tracking = $this->actingAs($this->admin)->get(route('admin.lead-tracking.show', $lead->id));
        $tracking->assertOk();
        $evidence['lead_tracking'] = ['total' => $tracking->viewData('totalAmount'), 'received' => $tracking->viewData('receivedAmount'),
            'balance' => $tracking->viewData('balanceAmount')];
        $this->assertSame([$total, $approved, $pending], array_map(fn ($v) => round((float) $v, 2), array_values($evidence['lead_tracking'])), 'Lead Tracking');
        $this->assertMatchesRegularExpression('/>Pending Amount<\/p>\s*<h4[^>]*>₹'.preg_quote(number_format($pending, 2), '/').'<\/h4>/u', $tracking->getContent(), 'Lead Tracking label');

        // Sales Report (signed Customer Balance) on screen, XLSX and CSV - only bookings with a report status.
        $sales = $this->exportRow(route('admin.report.sales.export', ['year' => 2026, 'month' => 11, 'format' => 'xlsx']), $name);
        $evidence['sales_report_xlsx'] = $sales ? array_intersect_key($sales, array_flip(['Total Customer Amount', 'Customer Received Amount', 'Customer Balance (Signed)', 'Ride Status'])) : null;
        $listed = in_array($kind, ['unpaid'], true) ? false : true;
        $this->assertSame($listed, $sales !== null, 'Sales Report lists '.$kind);
        if ($sales) {
            $this->assertSame([$total, $approved, $signed], [self::money($sales['Total Customer Amount']), self::money($sales['Customer Received Amount']),
                self::money($sales['Customer Balance (Signed)'])], 'Sales Report xlsx');
            $csv = $this->exportRow(route('admin.report.sales.export', ['year' => 2026, 'month' => 11, 'format' => 'csv']), $name);
            $screen = $this->tableRow(route('admin.report.sales', ['year' => 2026, 'month' => 11]), $name);
            foreach (['Total Customer Amount', 'Customer Received Amount', 'Customer Balance (Signed)'] as $column) {
                $this->assertSame(self::money($sales[$column]), self::money($csv[$column]), 'Sales Report csv '.$column);
                $this->assertSame(self::money($sales[$column]), self::money($screen[$column]), 'Sales Report screen '.$column);
            }
        }

        // Ride Status export (Pending Amount).
        $rides = $this->exportRow(route('admin.rides.ride-status.export', ['from_date' => '2026-11-01', 'to_date' => '2026-11-30',
            'name' => $name, 'format' => 'xlsx']), $name);
        $evidence['ride_status_xlsx'] = $rides ? array_intersect_key($rides, array_flip(['Customer Received Amount / Total Customer Amount', 'Pending Amount', 'Status'])) : null;
        if ($rides) {
            [$rideReceived, $rideTotal] = array_map([self::class, 'money'], explode('/', (string) $rides['Customer Received Amount / Total Customer Amount']));
            $this->assertSame([$approved, $total, $pending], [$rideReceived, $rideTotal, self::money($rides['Pending Amount'])], 'Ride Status export');
        }

        // Admin Report (Pending Amount).
        $admin = $this->tableRow(route('admin.report', ['from_date' => '2026-11-01', 'to_date' => '2026-12-31']), $name);
        $evidence['admin_report'] = $admin ? array_intersect_key($admin, array_flip(['Total Customer Amount', 'Pending Amount'])) : null;
        if ($admin) {
            $this->assertSame([$total, $pending], [self::money($admin['Total Customer Amount']), self::money($admin['Pending Amount'])], 'Admin Report');
        }

        // Payment Review list (Pending Amount; overpayment shown separately as excess).
        // The default view is the review queue; reviewed bookings are listed under the All status view (status=).
        $row = null;
        foreach ([[], ['status' => '']] as $filter) {
            $reviewUrl = route('admin.account.payment-review', ['search' => $name] + $filter);
            $review = $this->actingAs($this->admin)->get($reviewUrl);
            $review->assertOk();
            $row = collect($review->viewData('payments'))->first(fn ($p) => ($p->first_name ?? null) === $name);
            if ($row) break;
        }
        $review->assertSee('<span>Pending Amount</span>', false);
        $evidence['payment_review'] = $row ? ['total' => $row->total_amount, 'approved' => $row->received_amount_approved,
            'balance' => $row->balance, 'excess' => $row->excess] : null;
        $this->assertSame($kind !== 'unpaid', $row !== null, 'Payment Review lists every booking with a payment');
        if ($row) {
            $this->assertSame([$total, $approved, $pending, max(0.0, -$signed)], array_map(fn ($v) => round((float) $v, 2),
                [$row->total_amount, $row->received_amount_approved, $row->balance, $row->excess]), 'Payment Review');
            $cell = $this->tableRow($reviewUrl, $name)['Pending Amount'] ?? null;
            $evidence['payment_review_screen'] = $cell;
            $this->assertSame($pending > 0 ? '₹'.number_format($pending, 2) : '—', $cell, 'Payment Review Pending Amount column');
        }

        // Exceptional Dashboard (signed Customer Balance) for open overpaid bookings.
        $exceptional = app(ExceptionalOpenCases::class)->rows()->first(fn ($r) => $r->lead_id === $lead->id);
        $evidence['exceptional'] = $exceptional ? ['total' => $exceptional->total_amount, 'received' => $exceptional->received_amount,
            'balance' => $exceptional->balance] : null;
        if ($kind === 'overpaid') {
            $this->assertNotNull($exceptional, 'overpaid booking is an exceptional case');
        }
        if ($exceptional) {
            $this->assertSame([$total, $approved, $signed], array_map(fn ($v) => round((float) $v, 2),
                [$exceptional->total_amount, $exceptional->received_amount, $exceptional->balance]), 'Exceptional');
            $screen = $this->tableRow(route('admin.account.exceptional'), $name);
            $evidence['exceptional_screen'] = $screen['Customer Balance (Signed)'] ?? null;
            $this->assertSame($signed, self::money($screen['Customer Balance (Signed)'] ?? 'missing'), 'Exceptional Customer Balance (Signed) column');
        }

        if ($dir = getenv('CRM_BALANCE_EVIDENCE_DIR')) {
            @mkdir($dir, 0777, true);
            file_put_contents($dir.'/balance-'.$kind.'.json', json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
