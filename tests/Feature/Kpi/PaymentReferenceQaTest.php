<?php

namespace Tests\Feature\Kpi;

use App\Http\Controllers\PaymentReviewController;
use App\Models\UserType;
use App\Support\PaymentReviewSearch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Payment reference QA: literal search, export parity, safe validation and
 * errors, reference comparison policy and history escaping. In-memory SQLite.
 */
class PaymentReferenceQaTest extends KpiFeatureTestCase
{
    private $actor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'session.driver' => 'array']);
        $this->actor = $this->createUserWithRole('Payment reviewer', UserType::ACCOUNTS_EXECUTIVE);
        $this->actingAs($this->actor);
        Schema::table('lead_followups', function (Blueprint $t) {
            $t->text('service_ids')->nullable(); $t->text('extra_service_ids')->nullable(); $t->boolean('pricing_revision')->nullable();
            $t->string('payment_method')->nullable(); $t->string('parent_followup_id')->nullable(); $t->text('file')->nullable();
            $t->decimal('service_amount', 15, 2)->nullable(); $t->decimal('discount_amount', 15, 2)->nullable(); $t->text('service_details')->nullable();
        });
        Schema::table('clients', function (Blueprint $t) { $t->string('email')->nullable(); $t->string('alternate_number')->nullable(); });
        Schema::create('lead_rides', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->uuid('lead_id'); $t->dateTime('from_date')->nullable(); $t->dateTime('to_date')->nullable();
            $t->string('from_place')->nullable(); $t->string('to_place')->nullable();
        });
        Schema::create('services', function (Blueprint $t) { $t->uuid('id')->primary(); $t->string('service'); });
        Schema::create('extra_services', function (Blueprint $t) { $t->uuid('id')->primary(); $t->string('extra_service'); });
        foreach (['countries', 'cities'] as $table) Schema::create($table, function (Blueprint $t) { $t->uuid('id')->primary(); $t->string('name'); });
        view()->getFinder()->prependLocation(base_path('tests/Fixtures/kpi-tools/views'));
    }

    /** An approved installment with a stored reference (and optional narration). */
    private function installment(?string $reference, ?string $lead = null, ?string $narration = null, string $customer = 'Payment customer'): string
    {
        $lead = $lead ?? $this->createLeadFor($this->actor, $customer);
        $followup = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $followup, 'lead_id' => $lead, 'status' => 3, 'total_amount' => 1000, 'received_amount' => 100,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('payment_audit_trail')->insert(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup, 'paid_amount' => 100,
            'payment_status' => 1, 'payment_reference' => $reference, 'narration' => $narration, 'paid_date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        return $lead;
    }

    private function pendingPayment(?string $lead = null): array
    {
        $lead = $lead ?? $this->createLeadFor($this->actor, 'Pending customer');
        $followup = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $followup, 'lead_id' => $lead, 'status' => 3, 'total_amount' => 1000, 'received_amount' => 250,
            'created_at' => now(), 'updated_at' => now()]);
        return [$lead, $followup];
    }

    private function listedLeads(array $query): array
    {
        $ids = [];
        $this->get(route('admin.account.payment-review', $query + ['status' => '']))->assertOk()
            ->assertViewHas('payments', function ($rows) use (&$ids) { $ids = collect($rows)->pluck('lead_id')->map(fn ($id) => (string) $id)->sort()->values()->all(); return true; });
        return $ids;
    }

    private function exportedReferences(array $query): array
    {
        config(['excel.temporary_files.local_path' => sys_get_temp_dir()]);
        $response = $this->get(route('admin.account.payment-review.export', $query + ['status' => '', 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString()]))
            ->assertOk()->assertDownload();
        $file = $response->baseResponse->getFile()->getPathname();
        try {
            $sheet = IOFactory::load($file)->getActiveSheet();
            $this->assertSame('Payment Reference', $sheet->getCell('F1')->getValue());
            $refs = [];
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $value = $sheet->getCell('F' . $row)->getValue();
                if ($value !== null && $value !== '') $refs[] = (string) $value;
            }
            sort($refs);
            return $refs;
        } finally { @unlink($file); }
    }

    /* ---------- Fix 2: literal LIKE wildcards, list = export ---------- */

    public function test_percent_and_underscore_are_literal_in_list_and_export(): void
    {
        $percent = $this->installment('AB%12');
        $underscore = $this->installment('AB_12');
        $this->installment('ABX12');
        $this->installment('ABY12');

        $this->assertSame([$percent], $this->listedLeads(['search' => 'AB%12']));
        $this->assertSame([$underscore], $this->listedLeads(['search' => 'AB_12']));
        $this->assertSame([$percent], $this->listedLeads(['search' => 'ab%12']), 'ASCII case-insensitive');
        $this->assertSame([], $this->listedLeads(['search' => '%']), 'a bare % never expands to every payment');
        $this->assertSame([], $this->listedLeads(['search' => '_']));
        $this->assertSame([], $this->listedLeads(['search' => 'AB__2']));

        $this->assertSame(['AB_12'], $this->exportedReferences(['search' => 'AB_12']));
        $this->assertSame(['AB%12'], $this->exportedReferences(['search' => 'AB%12']));
        $this->assertSame([], $this->exportedReferences(['search' => '%']));
    }

    public function test_generic_substring_search_and_multiple_installments_still_work(): void
    {
        $lead = $this->installment('UTR 0001/A', null, null, 'Riya Sharma');
        $this->installment('UTR-0002', $lead);
        $other = $this->installment('pay_OTHER123', null, null, 'Arjun Mehta');

        $this->assertSame([$lead], $this->listedLeads(['search' => 'sharma']), 'substring, case-insensitive');
        $this->assertSame([$lead], $this->listedLeads(['search' => 'RIYA']));
        $this->assertSame([$lead], $this->listedLeads(['search' => 'UTR-0002']), 'second installment reference');
        $this->assertSame([$lead], $this->listedLeads(['search' => 'utr 0001/a']), 'space, slash, leading zeros');
        $this->assertSame([$other], $this->listedLeads(['search' => 'PAY_other123']));
        $this->assertSame(['UTR 0001/A', 'UTR-0002'], collect($this->exportedReferences(['search' => 'Sharma']))
            ->flatMap(fn ($cell) => preg_split('/\s*[\r\n,]+\s*/', $cell))->filter()->unique()->sort()->values()->all());
    }

    public function test_narration_derived_historical_ids_are_matched_literally(): void
    {
        $legacy = $this->installment(null, null, 'Received via UPI. UTR: 123456789012 thanks');
        $this->installment(null, null, 'UTR: 123456789912');
        $this->assertSame([$legacy], PaymentReviewController::paymentReferenceLeadIds('123456789012'));
        $this->assertSame([], PaymentReviewController::paymentReferenceLeadIds('1234567890_2'));
        $this->assertSame([], PaymentReviewController::paymentReferenceLeadIds('12345678901%'));
        $this->assertSame([$legacy], $this->listedLeads(['search' => '123456789012']));
    }

    public function test_search_pagination_counts_only_literal_matches(): void
    {
        for ($i = 0; $i < 23; $i++) $this->installment('BATCH_' . str_pad((string) $i, 3, '0', STR_PAD_LEFT));
        for ($i = 0; $i < 5; $i++) $this->installment('BATCHX' . $i);
        $this->get(route('admin.account.payment-review', ['status' => '', 'search' => 'BATCH_007', 'per_page' => 10]))->assertOk()
            ->assertViewHas('paymentsPaginator', fn ($p) => $p->total() === 1);
        // Generic substring on the customer name keeps paginating normally.
        $this->get(route('admin.account.payment-review', ['status' => '', 'search' => 'customer', 'per_page' => 10]))->assertOk()
            ->assertViewHas('paymentsPaginator', fn ($p) => $p->total() === 28 && $p->lastPage() === 3);
    }

    /* ---------- Fix 4: one comparison policy ---------- */

    public function test_reference_policy_is_ascii_case_insensitive_and_unicode_exact(): void
    {
        $unicode = $this->installment('É-ref-01');
        $this->assertSame([$unicode], PaymentReviewController::paymentReferenceLeadIds('É-REF-01'), 'ASCII letters fold');
        $this->assertSame([], PaymentReviewController::paymentReferenceLeadIds('é-ref-01'), 'non-ASCII letters must match exactly');
        $this->assertSame('É-ref-01', PaymentReviewSearch::asciiLower('É-REF-01'));
        $this->assertSame('ab!%12!_x!!', PaymentReviewSearch::escapeLike('ab%12_x!'));
        $this->assertSame(0, strcasecmp('ABC-01', 'abc-01'));
        $this->assertNotSame(0, strcasecmp('É', 'é'), 'PHP side uses the same ASCII-only rule');
    }

    /* ---------- Fix 3: validation, exact storage, safe errors ---------- */

    public function test_references_are_stored_exactly_and_unsafe_payloads_are_rejected(): void
    {
        foreach (['admin.account.payment-review.approve', 'admin.account.payment-history.approve'] as $route) {
            foreach (["REF\0X", "REF\x01X", "\xC3\x28bad-utf8"] as $bad) {
                [, $followup] = $this->pendingPayment();
                $before = [DB::table('lead_followups')->count(), DB::table('payment_audit_trail')->count()];
                // Form post (as the browser sends it): invalid UTF-8 cannot be JSON-encoded.
                $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
                    ->post(route($route, $followup), ['payment_method' => 'Bank Transfer', 'received_date' => now()->toDateString(),
                    'payment_reference' => $bad])->assertStatus(422)->assertJsonValidationErrors('payment_reference');
                $this->assertSame($before, [DB::table('lead_followups')->count(), DB::table('payment_audit_trail')->count()], 'nothing written');
            }
            [, $followup] = $this->pendingPayment();
            $this->postJson(route($route, $followup), ['payment_method' => 'Bank Transfer', 'received_date' => now()->toDateString(),
                'narration' => "Line 1\nLine <b>2</b>", 'payment_reference' => "UTR: 000123/AB-45 #x.y (Rs. 1,000) O'Neil & Co"])->assertOk();
            $audit = DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->first();
            $this->assertSame("UTR: 000123/AB-45 #x.y (Rs. 1,000) O'Neil & Co", $audit->payment_reference, 'punctuation, case and leading zeros kept');
            $this->assertSame("Line 1\nLine <b>2</b>", $audit->narration, 'stored narration unchanged');
        }
    }

    public function test_validation_boundary_edge_controls_c1_and_length(): void
    {
        $post = function (string $route, array $data) {
            [, $followup] = $this->pendingPayment();
            $response = $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
                ->post(route($route, $followup), $data + ['payment_method' => 'UPI', 'received_date' => now()->toDateString()]);
            return [$response, $followup];
        };
        foreach (['admin.account.payment-review.approve', 'admin.account.payment-history.approve'] as $route) {
            // Controls at the edges are checked BEFORE trimming (payment_reference is excluded from TrimStrings).
            foreach (["\0UTR-1", "UTR-1\0", "\x0BUTR-1", "UTR-1\x0B", "UTR\xC2\x85-1", "UTR\xC2\x9F-1", "UTR\xC2\x80-1"] as $bad) {
                $counts = [DB::table('lead_followups')->count(), DB::table('payment_audit_trail')->count()];
                [$response] = $post($route, ['payment_reference' => $bad]);
                $response->assertStatus(422)->assertJsonValidationErrors('payment_reference');
                $this->assertSame($counts[1], DB::table('payment_audit_trail')->count(), 'no audit written for ' . bin2hex($bad));
            }
            // 150 accepted exactly, 151 rejected (multibyte counted as characters).
            $ok150 = '0' . str_repeat('A', 148) . 'É';
            $this->assertSame(150, mb_strlen($ok150));
            [$response, $followup] = $post($route, ['payment_reference' => $ok150]);
            $response->assertOk();
            $this->assertSame($ok150, DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->value('payment_reference'));
            [$response] = $post($route, ['payment_reference' => $ok150 . 'Z']);
            $response->assertStatus(422)->assertJsonValidationErrors('payment_reference');
            // Outer spaces are normalized after validation; internal spaces, case, zeros kept.
            [$response, $followup] = $post($route, ['payment_reference' => '  007 Abc / x  ', 'narration' => '  note kept trimmed  ']);
            $response->assertOk();
            $audit = DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->first();
            $this->assertSame('007 Abc / x', $audit->payment_reference);
            $this->assertSame('note kept trimmed', $audit->narration, 'TrimStrings still trims other fields');
            // Whitespace-only reference stores no reference.
            [$response, $followup] = $post($route, ['payment_reference' => '   ']);
            $response->assertOk();
            $this->assertNull(DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->value('payment_reference'));
        }
        $except = new \ReflectionProperty(\App\Http\Middleware\TrimStrings::class, 'except');
        $except->setAccessible(true);
        $excepted = $except->getValue((new \ReflectionClass(\App\Http\Middleware\TrimStrings::class))->newInstanceWithoutConstructor());
        $this->assertSame(['current_password', 'password', 'password_confirmation', 'payment_reference'], $excepted,
            'only payment_reference was added; other fields keep being trimmed');
    }

    /**
     * Laravel skips non-implicit rules when trim($value) === '' and PHP trim()
     * also strips NUL and VT, so these values used to bypass max/SafeText.
     */
    public function test_trim_empty_equivalent_references_are_validated_on_both_routes(): void
    {
        $send = function (string $route, array $data) {
            [, $followup] = $this->pendingPayment();
            $before = DB::table('lead_followups')->where('id', $followup)->first();
            $response = $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
                ->post(route($route, $followup), $data + ['payment_method' => 'UPI', 'received_date' => now()->toDateString()]);
            return [$response, $followup, $before];
        };
        $rejected = [
            '151 spaces' => str_repeat(' ', 151),
            'NUL only' => "\0",
            'NULs only' => "\0\0\0",
            'VT only' => "\x0B",
            'space-wrapped NUL' => " \0 ",
            'space-wrapped VT' => "  \x0B  ",
            'tab-wrapped NUL' => "\t\0\n",
            'C1 only' => "\xC2\x85",
            'space-wrapped C1' => " \xC2\x9F ",
            'invalid UTF-8' => "\xC3\x28",
            'invalid UTF-8 only byte' => "\xFF",
            '151 printable' => str_repeat('7', 151),
            '150 spaces + NUL' => str_repeat(' ', 150) . "\0",
        ];
        foreach (['admin.account.payment-review.approve', 'admin.account.payment-history.approve'] as $route) {
            foreach ($rejected as $label => $bad) {
                $audits = DB::table('payment_audit_trail')->count();
                [$response, $followup, $before] = $send($route, ['payment_reference' => $bad]);
                $response->assertStatus(422)->assertJsonValidationErrors('payment_reference');
                $this->assertSame($audits, DB::table('payment_audit_trail')->count(), "$route: no audit for $label");
                $this->assertEquals((array) $before, (array) DB::table('lead_followups')->where('id', $followup)->first(),
                    "$route: follow-up (amounts/status) untouched for $label");
            }
            $this->assertStringContainsString('150', $send($route, ['payment_reference' => str_repeat(' ', 151)])[0]->json('errors.payment_reference.0'));

            // Missing, empty, whitespace-only (<=150): accepted, stored as no reference.
            foreach (['missing' => null, 'empty' => '', 'spaces' => '   ', '150 spaces' => str_repeat(' ', 150), 'tab/newline' => "\t\r\n "] as $label => $value) {
                [$response, $followup] = $send($route, $value === null ? [] : ['payment_reference' => $value]);
                $response->assertOk();
                $this->assertNull(DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->value('payment_reference'), "$route: $label stores null");
            }

            // Real-world formats, exact storage (leading zeros, punctuation, case).
            foreach (['412345678901', 'user.name-1@okhdfcbank', 'HDFCR52024113012345678', 'NEFT/N123456789/000123',
                      'pay_NxYz12AbC3dEfG', 'order_Ab9#2 (Rs.1,000)', '0000045', str_repeat('9', 150)] as $good) {
                [$response, $followup] = $send($route, ['payment_reference' => $good]);
                $response->assertOk();
                $this->assertSame($good, DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->value('payment_reference'), "$route: $good kept");
            }
        }
    }

    /* ---------- Wave 2: bulk approval references and approval-date reporting ---------- */

    /** Two submitted installments on one booking, awaiting approval. */
    /** The real activity_audits schema, so approval events are recorded and queried. */
    private function withActivityAudits(): void
    {
        if (Schema::hasTable('activity_audits')) return;
        Schema::create('activity_audits', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->uuid('actor_id')->nullable(); $t->string('actor_name')->nullable(); $t->string('actor_role')->nullable();
            $t->string('module', 80); $t->string('action', 120); $t->uuid('entity_id')->nullable(); $t->string('entity_type')->nullable();
            $t->uuid('lead_id')->nullable(); $t->uuid('client_id')->nullable(); $t->json('old_values')->nullable(); $t->json('new_values')->nullable();
            $t->json('meta')->nullable(); $t->ipAddress('ip_address')->nullable(); $t->string('user_agent', 500)->nullable(); $t->timestamps();
        });
    }

    private function twoPendingInstallments(): array
    {
        $this->withActivityAudits();
        [$lead, $first] = $this->pendingPayment();
        $second = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $second, 'lead_id' => $lead, 'status' => 4, 'total_amount' => 1000,
            'received_amount' => 300, 'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()]);
        return [$lead, $first, $second];
    }

    private function approveAll(string $followup, array $data)
    {
        return $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('admin.account.payment-review.approve-all', $followup), $data + ['payment_method' => 'Bank Transfer', 'received_date' => now()->toDateString()]);
    }

    public function test_bulk_approval_stores_each_installment_reference_and_lists_and_exports_once(): void
    {
        [$lead, $first, $second] = $this->twoPendingInstallments();
        $this->approveAll($first, ['payment_references' => [$first => '  UTR: 000123/AB-45  ', $second => 'pay_NxYz12AbC3dEfG']])->assertOk();

        $this->assertSame('UTR: 000123/AB-45', DB::table('payment_audit_trail')->where('lead_followup_id', $first)->value('payment_reference'));
        $this->assertSame('pay_NxYz12AbC3dEfG', DB::table('payment_audit_trail')->where('lead_followup_id', $second)->value('payment_reference'));
        // Approve All moves the submitted rows to status 8; they must stay listed (once) and exported.
        $this->assertSame([8, 8], DB::table('lead_followups')->whereIn('id', [$first, $second])->pluck('status')->map(fn ($s) => (int) $s)->all());
        $this->assertSame([$lead], $this->listedLeads(['search' => 'pay_NxYz12AbC3dEfG']));
        $this->assertSame([$lead], $this->listedLeads(['search' => 'UTR: 000123/AB-45']));
        $exported = collect($this->exportedReferences(['search' => 'pay_NxYz12AbC3dEfG']))
            ->flatMap(fn ($cell) => preg_split('/\s*[\r\n,]+\s*/', $cell))->filter()->unique()->sort()->values()->all();
        $this->assertSame(['UTR: 000123/AB-45', 'pay_NxYz12AbC3dEfG'], $exported);
    }

    public function test_invalid_bulk_input_writes_nothing(): void
    {
        foreach (['bad reference' => fn ($ids) => [$ids[0] => "\0", $ids[1] => 'UTR-OK-1'],
                  'over-long' => fn ($ids) => [$ids[1] => str_repeat(' ', 151)],
                  'C1' => fn ($ids) => [$ids[0] => "UTR\xC2\x85"],
                  'foreign installment' => fn ($ids) => [(string) Str::uuid() => 'UTR-OK-2']] as $label => $references) {
            [, $first, $second] = $this->twoPendingInstallments();
            $before = DB::table('lead_followups')->whereIn('id', [$first, $second])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            $audits = DB::table('payment_audit_trail')->count();
            $response = $this->approveAll($first, ['payment_references' => $references([$first, $second])])->assertStatus(422);
            $this->assertNotEmpty(array_filter(array_keys($response->json('errors')), fn ($key) => str_starts_with($key, 'payment_references')), $label);
            $this->assertSame($audits, DB::table('payment_audit_trail')->count(), "$label: no audit written");
            $this->assertEquals($before, DB::table('lead_followups')->whereIn('id', [$first, $second])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), "$label: follow-ups untouched");
        }
        [, $first] = $this->twoPendingInstallments();
        // Edge NUL is trimmed by TrimStrings for ordinary fields (as on every route); inner NUL must be refused.
        $this->approveAll($first, ['payment_method' => "U\0PI"])->assertStatus(422)->assertJsonValidationErrors('payment_method');
    }

    public function test_bulk_approval_keeps_an_existing_reference_when_none_is_supplied(): void
    {
        [, $first, $second] = $this->twoPendingInstallments();
        DB::table('payment_audit_trail')->insert(['id' => (string) Str::uuid(), 'lead_followup_id' => $first, 'paid_amount' => 250,
            'payment_status' => 0, 'payment_reference' => 'RRN-0007/KEEP', 'paid_date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->approveAll($first, ['payment_references' => [$second => 'NEW-REF-0001']])->assertOk();
        $this->assertSame('RRN-0007/KEEP', DB::table('payment_audit_trail')->where('lead_followup_id', $first)->value('payment_reference'));
        $this->assertSame('NEW-REF-0001', DB::table('payment_audit_trail')->where('lead_followup_id', $second)->value('payment_reference'));
    }

    public function test_approval_date_filter_and_approved_today_use_the_approval_event_not_created_or_updated_at(): void
    {
        // Submitted 10 days ago with a backdated receipt, approved today.
        $this->withActivityAudits();
        [$lead, $followup] = $this->pendingPayment();
        DB::table('lead_followups')->where('id', $followup)->update(['created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10)]);
        $this->withHeaders(['Accept' => 'application/json'])->post(route('admin.account.payment-review.approve', $followup), [
            'payment_method' => 'UPI', 'received_date' => now()->subDays(12)->toDateString(), 'payment_reference' => 'UTR-APPROVED-TODAY'])->assertOk();
        $today = now()->toDateString();

        $this->assertSame([$lead], $this->listedLeads(['approved_from' => $today, 'approved_to' => $today]));
        $this->assertSame([], $this->listedLeads(['approved_from' => now()->subDays(10)->toDateString(), 'approved_to' => now()->subDays(1)->toDateString()]));
        $this->assertSame([], $this->listedLeads(['from_date' => $today, 'to_date' => $today]), 'created-date filter is unchanged and separate');
        $this->assertSame(now()->subDays(12)->toDateString(), substr((string) DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->value('paid_date'), 0, 10), 'receipt date kept');

        // Approved Today counts the approval event; an unrelated edit today does not.
        $legacy = $this->installment('LEGACY-EDITED-TODAY');
        DB::table('payment_audit_trail')->where('payment_reference', 'LEGACY-EDITED-TODAY')->update(['updated_at' => now()]);
        $this->get(route('admin.account.payment-review', ['status' => '']))->assertOk()
            ->assertViewHas('reviewSummary', fn ($summary) => $summary['approved_today_count'] === 1 && (float) $summary['approved_today_amount'] === 250.0);
        $this->assertNotSame([$legacy], $this->listedLeads(['approved_from' => $today]), 'no approval event, so not in the approval filter');
    }

    public function test_server_errors_are_safe_logged_and_leave_no_partial_records(): void
    {
        $this->app->instance(\App\Services\ActivityAuditService::class, new class extends \App\Services\ActivityAuditService {
            public function record(string $module, string $action, ?\Illuminate\Database\Eloquent\Model $entity = null, array $oldValues = [], array $newValues = [], array $meta = []): ?\App\Models\ActivityAudit
            {
                throw new \RuntimeException('SQLSTATE[22021]: character not in repertoire: secret-db-detail');
            }
        });
        foreach (['admin.account.payment-review.approve', 'admin.account.payment-history.approve'] as $route) {
            [, $followup] = $this->pendingPayment();
            $before = [DB::table('lead_followups')->count(), DB::table('payment_audit_trail')->count()];
            $response = $this->postJson(route($route, $followup), ['payment_method' => 'UPI', 'received_date' => now()->toDateString(), 'payment_reference' => 'UTR-1']);
            $response->assertStatus(500)->assertJsonPath('success', false);
            $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
            $this->assertStringNotContainsString('secret-db-detail', $response->getContent());
            $this->assertStringContainsString('No changes were saved', $response->json('message'));
            $this->assertSame($before, [DB::table('lead_followups')->count(), DB::table('payment_audit_trail')->count()], 'rolled back');
        }
    }

    public function test_denied_roles_cannot_approve(): void
    {
        [, $followup] = $this->pendingPayment();
        foreach ([UserType::SALES_EXECUTIVE, UserType::HR] as $role) {
            $this->actingAs($this->createUserWithRole('Denied ' . $role, $role));
            foreach (['admin.account.payment-review.approve', 'admin.account.payment-history.approve', 'admin.account.payment-review.approve-all'] as $route) {
                $this->postJson(route($route, $followup), ['payment_method' => 'UPI', 'received_date' => now()->toDateString(),
                    'payment_references' => [$followup => 'UTR-DENIED-1']])->assertForbidden();
            }
        }
        $this->assertSame(3, (int) DB::table('lead_followups')->where('id', $followup)->value('status'), 'bulk route did not change the follow-up');
        $this->assertSame(0, DB::table('payment_audit_trail')->count());
    }

    /* ---------- Fix 1 / Fix 5: escaping and error mapping in the view ---------- */

    public function test_history_view_escapes_dynamic_text_and_maps_errors_safely(): void
    {
        $source = file_get_contents(resource_path('views/admin/account/payment-review/payment-review.blade.php'));
        foreach (['${auditEntry.narration}', '${payment.followup_note}', '${auditEntry?.payment_method', '${ride.from_place', '${ride.to_place'] as $raw) {
            $this->assertStringNotContainsString($raw, $source, 'raw interpolation removed: ' . $raw);
        }
        foreach (['prEsc(auditEntry.narration)', 'prEsc(payment.followup_note)', 'metaParts.map(prEsc)', 'prEsc(reference)', 'function prEsc(value)'] as $safe) {
            $this->assertStringContainsString($safe, $source);
        }
        foreach (["status === 422", "status === 403", "status === 419", "status === 409", "status >= 500", "status === 0"] as $branch) {
            $this->assertStringContainsString($branch, $source);
        }
        $this->assertStringNotContainsString('xhr.responseText', $source, 'raw server responses are never shown');
        $this->assertStringContainsString("$('#error-message-text').text(", $source, 'error text is set as text, not HTML');
    }
}
