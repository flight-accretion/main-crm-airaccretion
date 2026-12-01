<?php
namespace Tests\Feature;

use App\Http\Controllers\PaymentReviewController;
use App\Models\{Lead, LeadFollowup, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Payment Reference on real PostgreSQL (isolated QA database only; every test
 * rolls back): both approval endpoints, raw-input validation before
 * normalization, exact varchar(150) storage, ASCII-only case-insensitive
 * reference matching via translate(), literal ILIKE search and XLSX parity.
 */
class PaymentReferencePostgresTest extends IsolatedWave2PostgresTestCase
{
    private const ROUTES = ['admin.account.payment-review.approve', 'admin.account.payment-history.approve'];

    protected function setUp(): void
    {
        parent::setUp();
        if (!\App\Models\PaymentAuditTrail::hasPaymentReferenceColumn()) {
            $this->markTestSkipped('QA database lacks the payment_reference migration.');
        }
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
    }

    /** A fresh lead with one follow-up awaiting payment approval. */
    private function pendingFollowup(): LeadFollowup
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->id = (string) Str::uuid();
        $lead->saveQuietly();
        $followup = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $followup->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
            'total_amount' => 1000, 'service_amount' => 1000, 'discount_amount' => 0, 'received_amount' => 250,
            'pricing_revision' => true, 'file' => null, 'created_at' => now(), 'updated_at' => now()])->saveQuietly();
        return $followup;
    }

    private function approveWith(string $route, LeadFollowup $followup, array $data)
    {
        return $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post(route($route, $followup->id), $data + ['payment_method' => 'UPI', 'received_date' => now()->toDateString()]);
    }

    private function storedReference(LeadFollowup $followup): ?string
    {
        return DB::table('payment_audit_trail')->where('lead_followup_id', $followup->id)->value('payment_reference');
    }

    public function test_unsafe_and_overlong_references_are_rejected_before_any_write_on_both_routes(): void
    {
        $rejected = [
            '151 spaces' => str_repeat(' ', 151), 'NUL only' => "\0", 'VT only' => "\x0B", 'space-wrapped NUL' => " \0 ",
            'edge NUL' => "UTR-1\0", 'C1' => "UTR\xC2\x85-1", 'space-wrapped C1' => " \xC2\x9F ", 'invalid UTF-8' => "\xC3\x28",
            '151 printable' => str_repeat('7', 151), '151 multibyte' => str_repeat('É', 151),
        ];
        foreach (self::ROUTES as $route) {
            foreach ($rejected as $label => $bad) {
                $followup = $this->pendingFollowup();
                $before = (array) DB::table('lead_followups')->where('id', $followup->id)->first();
                $audits = DB::table('payment_audit_trail')->count();
                $this->approveWith($route, $followup, ['payment_reference' => $bad])
                    ->assertStatus(422)->assertJsonValidationErrors('payment_reference');
                $this->assertSame($audits, DB::table('payment_audit_trail')->count(), "$route $label: no audit row");
                $this->assertEquals($before, (array) DB::table('lead_followups')->where('id', $followup->id)->first(), "$route $label: follow-up untouched");
                $this->assertGreaterThan(0, DB::transactionLevel(), 'outer rollback transaction still open');
            }
        }
    }

    public function test_valid_references_are_stored_exactly_in_postgres_on_both_routes(): void
    {
        $accepted = [
            '412345678901', 'user.name-1@okhdfcbank', 'HDFCR52024113012345678', 'NEFT/N123456789/000123',
            'pay_NxYz12AbC3dEfG', "UTR: 000123/AB-45 #x.y (Rs. 1,000) O'Neil & Co", '0000045',
            '0' . str_repeat('A', 148) . 'É', str_repeat('É', 150),
        ];
        foreach (self::ROUTES as $route) {
            foreach ($accepted as $good) {
                $followup = $this->pendingFollowup();
                $this->approveWith($route, $followup, ['payment_reference' => $good])->assertOk();
                $this->assertSame($good, $this->storedReference($followup), "$route stores exactly");
            }
            foreach (['missing' => null, 'empty' => '', 'whitespace' => '   ', '150 spaces' => str_repeat(' ', 150)] as $label => $value) {
                $followup = $this->pendingFollowup();
                $this->approveWith($route, $followup, $value === null ? [] : ['payment_reference' => $value])->assertOk();
                $this->assertNull($this->storedReference($followup), "$route $label stores null");
            }
            $followup = $this->pendingFollowup();
            $this->approveWith($route, $followup, ['payment_reference' => '  007 Abc / x  '])->assertOk();
            $this->assertSame('007 Abc / x', $this->storedReference($followup), "$route trims outer whitespace only");
        }
    }

    public function test_bulk_approval_references_rollback_and_approval_date_reporting_on_postgres(): void
    {
        $first = $this->pendingFollowup();
        $second = $first->replicate();
        $second->forceFill(['id' => (string) Str::uuid(), 'status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 'received_amount' => 300,
            'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10)])->saveQuietly();
        $bulk = fn (array $data) => $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('admin.account.payment-review.approve-all', $first->id), $data + ['payment_method' => 'Bank Transfer', 'received_date' => now()->subDays(12)->toDateString()]);

        // Invalid input on any installment: 422, nothing written, transaction still usable.
        $audits = DB::table('payment_audit_trail')->count();
        $bulk(['payment_references' => [$first->id => 'UTR-OK-77', $second->id => "\0"]])->assertStatus(422);
        $bulk(['payment_references' => [(string) Str::uuid() => 'UTR-OK-78']])->assertStatus(422);
        $this->assertSame($audits, DB::table('payment_audit_trail')->count());
        $this->assertSame([3, 4], LeadFollowup::whereIn('id', [$first->id, $second->id])->orderBy('received_amount')->pluck('status')->map(fn ($s) => (int) $s)->all());

        $tag = strtoupper(Str::random(6));
        $bulk(['payment_references' => [$first->id => "NEFT/{$tag}/000123", $second->id => "000{$tag}-AB"]])->assertOk();
        $this->assertSame("NEFT/{$tag}/000123", $this->storedReference($first));
        $this->assertSame("000{$tag}-AB", $this->storedReference($second));

        // Approve All installments stay listed once and are found by approval date, not created date.
        $today = now()->toDateString();
        $listed = function (array $query): array {
            $ids = [];
            $this->get(route('admin.account.payment-review', $query + ['status' => '', 'per_page' => 100]))->assertOk()
                ->assertViewHas('payments', function ($rows) use (&$ids) {
                    $ids = collect($rows)->pluck('lead_id')->map(fn ($id) => (string) $id)->values()->all();
                    return true;
                });
            return $ids;
        };
        $this->assertSame([(string) $first->lead_id], $listed(['search' => "000{$tag}-AB"]));
        $this->assertSame([(string) $first->lead_id], $listed(['search' => "000{$tag}-AB", 'approved_from' => $today, 'approved_to' => $today]));
        $this->assertSame([], $listed(['search' => "000{$tag}-AB", 'approved_to' => now()->subDay()->toDateString()]));
        $this->get(route('admin.account.payment-review', ['status' => '']))->assertOk()
            ->assertViewHas('reviewSummary', fn ($summary) => $summary['approved_today_count'] >= 2);
    }

    public function test_reference_matching_search_and_export_use_one_literal_policy_on_postgres(): void
    {
        $tag = strtoupper(Str::random(6));
        $refs = ["PG{$tag}%12", "PG{$tag}_12", "PG{$tag}X12", "É-{$tag}-01"];
        $leads = [];
        foreach ($refs as $ref) {
            $followup = $this->pendingFollowup();
            $this->approveWith(self::ROUTES[0], $followup, ['payment_reference' => $ref])->assertOk();
            $leads[$ref] = (string) $followup->lead_id;
        }

        // Exact reference matching: ASCII folds, non-ASCII must match exactly, wildcards literal.
        $this->assertSame([$leads["PG{$tag}%12"]], PaymentReviewController::paymentReferenceLeadIds(strtolower("PG{$tag}%12")));
        $this->assertSame([$leads["É-{$tag}-01"]], PaymentReviewController::paymentReferenceLeadIds("É-" . strtolower($tag) . "-01"));
        $this->assertSame([], PaymentReviewController::paymentReferenceLeadIds("é-{$tag}-01"));
        $this->assertSame([], PaymentReviewController::paymentReferenceLeadIds("PG{$tag}_1%"));

        $listed = function (string $search): array {
            $ids = [];
            $this->get(route('admin.account.payment-review', ['status' => '', 'search' => $search, 'per_page' => 100]))->assertOk()
                ->assertViewHas('payments', function ($rows) use (&$ids) {
                    $ids = collect($rows)->pluck('lead_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
                    return true;
                });
            return $ids;
        };
        $this->assertSame([$leads["PG{$tag}_12"]], $listed("pg{$tag}_12"), '_ is literal, ASCII case-insensitive');
        $this->assertSame([$leads["PG{$tag}%12"]], $listed("PG{$tag}%12"), '% is literal');

        config(['excel.temporary_files.local_path' => sys_get_temp_dir()]);
        $response = $this->get(route('admin.account.payment-review.export', ['status' => '', 'search' => "PG{$tag}_12",
            'from_date' => now()->toDateString(), 'to_date' => now()->toDateString()]))->assertOk()->assertDownload();
        $file = $response->baseResponse->getFile()->getPathname();
        try {
            $sheet = IOFactory::load($file)->getActiveSheet();
            $this->assertSame('Payment Reference', $sheet->getCell('F1')->getValue());
            $cells = [];
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $value = $sheet->getCell('F' . $row)->getValue();
                if ($value !== null && $value !== '') $cells[] = (string) $value;
            }
            $this->assertSame(["PG{$tag}_12"], $cells, 'export matches the list for the same literal search');
        } finally {
            @unlink($file);
        }
    }
}
