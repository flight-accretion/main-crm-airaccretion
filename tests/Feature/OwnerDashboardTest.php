<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\LeadFollowup;
use App\Models\User;
use App\Models\UserType;
use App\Services\Accounts\AccountsHomeService;
use App\Services\TargetResolverService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OwnerDashboardTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = DB::getDefaultConnection();

        config()->set('database.default', 'owner_testing');
        config()->set('database.connections.owner_testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        DB::purge('owner_testing');
        DB::reconnect('owner_testing');
        DB::setDefaultConnection('owner_testing');

        $this->createSchema();
        $this->seedRoles();
    }

    protected function tearDown(): void
    {
        DB::disconnect('owner_testing');
        DB::setDefaultConnection($this->originalConnection);
        DB::purge('owner_testing');

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* Access control                                                      */
    /* ------------------------------------------------------------------ */

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.owner.dashboard'))->assertRedirect(route('login'));
    }

    public function test_owner_login_redirects_to_owner_dashboard(): void
    {
        $owner = $this->makeUser('Owner', UserType::OWNER);
        $owner->password = Hash::make('owner-password');
        $owner->save();

        $this->post(route('login.attempt'), [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect(route('admin.owner.dashboard'));
    }

    public function test_sales_executive_gets_403(): void
    {
        $this->actingAs($this->makeUser('Sales Exec', UserType::SALES_EXECUTIVE))
            ->get(route('admin.owner.dashboard'))
            ->assertForbidden();
    }

    public function test_owner_refund_submission_reaches_shared_validation(): void
    {
        $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->postJson(route('admin.refunds.store'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('followup_id');
    }

    public function test_owner_can_open_a_sidebar_page_that_is_otherwise_limited_to_accounts(): void
    {
        $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.account.dashboard'))
            ->assertOk()
            ->assertSee('Accounts Dashboard');
    }

    public function test_owner_can_monitor_live_lead_chat(): void
    {
        $owner = $this->makeUser('Owner', UserType::OWNER);
        $clientId = (string) Str::uuid();
        $leadId = (string) Str::uuid();
        $conversationId = (string) Str::uuid();

        DB::table('clients')->insert(['id' => $clientId, 'name' => 'WhatsApp Lead', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('leads')->insert(['id' => $leadId, 'client_id' => $clientId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_chat_conversations')->insert(['id' => $conversationId, 'lead_id' => $leadId, 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_chat_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'lead_id' => $leadId, 'body' => 'Vendor confirmation pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_chat_tasks')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'lead_id' => $leadId, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)
            ->get(route('admin.lead-chat.overview', ['search' => 'WhatsApp Lead', 'state' => 'needs_attention']))
            ->assertOk()
            ->assertSee('Read-only oversight')
            ->assertSee('WhatsApp Lead')
            ->assertSee('Vendor confirmation pending')
            ->assertSee('1 open task');
    }

    /* ------------------------------------------------------------------ */
    /* Dashboard render                                                    */
    /* ------------------------------------------------------------------ */

    public function test_owner_dashboard_renders(): void
    {
        $this->stubHeavyCollaborators();

        $lead = (string) Str::uuid();
        DB::table('leads')->insert(['id' => $lead, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_followups')->insert([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead,
            'status' => 3,
            'received_amount' => 5000,
            'total_amount' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('operation_cases')->insert(['id' => (string) Str::uuid(), 'lead_id' => $lead, 'type' => 'review', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.owner.dashboard'))
            ->assertOk()
            ->assertSee('Owner Dashboard')
            ->assertSee('Owner Rahul ji')
            ->assertSee('Live executive snapshot')
            // The approved label identifies the earned-revenue measure.
            ->assertSee('Earned Revenue Profit/Loss')
            ->assertSee('Email lead fetch')
            ->assertSee('Lead AI scoring')
            ->assertSee('Exceptional Dashboard')
            ->assertSee(route('admin.account.exceptional'))
            ->assertSee("document.addEventListener('DOMContentLoaded'", false)
            ->assertSee('ow-sales-chart');
    }

    public function test_failed_jobs_dialog_only_renders_known_exception_types(): void
    {
        $failures = [
            [(string) new \RuntimeException('qa_message_marker'), 'RuntimeException'],
            ["Illuminate\Queue\MaxAttemptsExceededException: qa_queue_message\nStack trace:\nqa_stack_marker", 'Illuminate\Queue\MaxAttemptsExceededException'],
            [(string) new \LogicException(), 'LogicException'],
            ["qa_fake_identifier_token_00af814f\nqa_stack_marker", 'Unknown exception'],
            ['sk-qa-prefix-28f4c0', 'Unknown exception'],
            ['<script>qa_html_marker</script>', 'Unknown exception'],
            ['Stack trace: qa_stack_marker', 'Unknown exception'],
            [null, 'Unknown exception'],
            ['', 'Unknown exception'],
        ];

        foreach ($failures as $index => [$exception]) {
            DB::table('failed_jobs')->insert([
                'connection' => 'database',
                'queue' => 'default',
                'payload' => 'qa_payload_marker',
                'exception' => $exception,
                'failed_at' => now()->addSeconds($index),
            ]);
        }

        $response = $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.owner.dashboard'))
            ->assertOk()
            ->assertViewHas('automation', fn ($automation) =>
                $automation['failed_jobs'] === count($failures)
                && array_column($automation['failed_job_details'], 'error_type') === array_reverse(array_column($failures, 1))
            )
            ->assertSee('id="owner-failed-jobs-open"', false)
            ->assertSee('id="owner-failed-jobs-close"', false);

        $html = $response->getContent();
        preg_match('~<dialog\s+id="owner-failed-jobs-dialog".*?</dialog>~s', $html, $dialog);
        $this->assertNotEmpty($dialog);
        foreach (array_unique(array_column($failures, 1)) as $label) {
            $this->assertStringContainsString('<td>'.e($label).'</td>', $dialog[0]);
        }
        foreach ([
            'qa_message_marker', 'qa_queue_message', 'qa_stack_marker', 'qa_payload_marker',
            'qa_fake_identifier_token_00af814f', 'sk-qa-prefix-28f4c0', 'qa_html_marker',
        ] as $marker) {
            $this->assertStringNotContainsString($marker, $html);
        }
    }

    public function test_profit_loss_endpoints_validate_dates_before_running_reports(): void
    {
        $this->actingAs($this->makeUser('Owner', UserType::OWNER));
        $screen = 'admin.report.profit-loss';
        $export = 'admin.report.profit-loss.export';
        $endpoints = [[$screen, []], [$export, ['format' => 'csv']], [$export, ['format' => 'xlsx']]];

        foreach ($endpoints as [$route, $format]) {
            foreach ([
                'from_date', 'to_date', 'from_create_date', 'to_create_date',
                'from_payment_date', 'to_payment_date',
            ] as $field) {
                foreach (['not-a-date', '2026-02-30', '2026-8-01', "2026-\0".'08-01'] as $date) {
                    $this->getJson(route($route, $format + [$field => $date]))
                        ->assertStatus(422)
                        ->assertJsonValidationErrors($field);
                }
            }

            foreach ([
                ['from_date', 'to_date'],
                ['from_create_date', 'to_create_date'],
                ['from_payment_date', 'to_payment_date'],
            ] as [$lower, $upper]) {
                $this->getJson(route($route, $format + [$lower => '2026-08-31', $upper => '2026-08-01']))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors($upper);
                $this->getJson(route($route, $format + [$lower => ['2026-08-01'], $upper => '2026-08-31']))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors($lower);
            }

            foreach (['from_date', 'from_create_date'] as $field) {
                $this->from(route($screen))
                    ->get(route($route, $format + [$field => 'not-a-date']))
                    ->assertRedirect(route($screen))
                    ->assertSessionHasErrors($field);
            }
        }
    }

    public function test_sales_cannot_access_profit_loss_screen_or_downloads(): void
    {
        $this->actingAs($this->makeUser('Sales Executive', UserType::SALES_EXECUTIVE));

        $this->getJson(route('admin.report.profit-loss', ['from_date' => 'not-a-date']))->assertForbidden();
        foreach (['csv', 'xlsx'] as $format) {
            $this->getJson(route('admin.report.profit-loss.export', [
                'format' => $format, 'from_create_date' => 'not-a-date',
            ]))->assertForbidden();
        }
    }

    public function test_dashboard_uses_real_source_dates_and_non_overlapping_source_buckets(): void
    {
        $this->stubHeavyCollaborators();
        $month = now()->startOfMonth();
        $leads = [];

        foreach (['email', 'whatsapp', 'ivr', 'both', 'other'] as $source) {
            $leads[$source] = (string) Str::uuid();
            DB::table('leads')->insert([
                'id' => $leads[$source],
                'created_at' => $month->copy()->addDay(),
                'updated_at' => $month->copy()->addDay(),
            ]);
        }

        foreach (['email', 'both'] as $source) {
            DB::table('email_lead_logs')->insert([
                'id' => (string) Str::uuid(),
                'lead_id' => $leads[$source],
                'received_at' => $month->copy()->addDay(),
                'created_at' => $month->copy()->addDays(2),
                'updated_at' => $month->copy()->addDays(2),
            ]);
        }

        foreach (['ivr', 'both'] as $source) {
            DB::table('ivr_call_logs')->insert([
                'id' => (string) Str::uuid(),
                'lead_id' => $leads[$source],
                'call_start_at' => $month->copy()->addDay(),
                'created_at' => $month->copy()->addDays(2),
                'updated_at' => $month->copy()->addDays(2),
            ]);
        }

        DB::table('whatsapp_lead_integrations')->insert([
            'id' => (string) Str::uuid(),
            'lead_id' => $leads['whatsapp'],
            'created_at' => $month->copy()->addDay(),
            'updated_at' => $month->copy()->addDay(),
        ]);

        $instagramLeadId = (string) Str::uuid();

        DB::table('leads')->insert([
            'id' => $instagramLeadId,
            'created_at' => $month->copy()->addDay(),
            'updated_at' => $month->copy()->addDay(),
        ]);

        DB::table('whatsapp_lead_integrations')->insert([
            'id' => (string) Str::uuid(),
            'lead_id' => $instagramLeadId,
            'payload' => json_encode([
                '_source' => 'instagram',
                '_source_label' => 'Instagram',
            ]),
            'created_at' => $month->copy()->addDay(),
            'updated_at' => $month->copy()->addDay(),
        ]);

        // Website Form is its own source (email_lead_logs.source_type = website_form).
        $websiteLeadId = (string) Str::uuid();
        DB::table('leads')->insert([
            'id' => $websiteLeadId,
            'created_at' => $month->copy()->addDay(),
            'updated_at' => $month->copy()->addDay(),
        ]);
        DB::table('email_lead_logs')->insert([
            'id' => (string) Str::uuid(),
            'lead_id' => $websiteLeadId,
            'source_type' => 'website_form',
            'received_at' => $month->copy()->addDay(),
            'created_at' => $month->copy()->addDay(),
            'updated_at' => $month->copy()->addDay(),
        ]);

        $response = $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.owner.dashboard'));
        $sources = $response->viewData('sources');
        $buckets = collect($sources['buckets'])->keyBy('label');

        $this->assertSame(7, $sources['total']);
        $this->assertSame(1, $buckets['Instagram']['count']);
        $this->assertSame(2, $buckets['Email']['count']);
        $this->assertSame(1, $buckets['Website Form']['count']);
        $this->assertSame(1, $buckets['WhatsApp']['count']);
        $this->assertSame(1, $buckets['IVR calls']['count']);
        // A lead with no source record is not assumed to be a manual entry:
        // the CRM stores no manual-entry evidence, so it is Unattributed / Unknown.
        $this->assertSame(0, $buckets['Manual / Other']['count']);
        $this->assertSame(1, $buckets['Unattributed / Unknown']['count']);
        $this->assertSame($sources['total'], $buckets->sum('count'));
        $this->assertArrayNotHasKey('Website', $buckets->all());
    }

    public function test_dashboard_pipeline_uses_latest_followup_status_per_monthly_lead(): void
    {
        $this->stubHeavyCollaborators();
        $month = now()->startOfMonth();
        $statuses = [
            [LeadFollowup::STATUS_ACTIVE, LeadFollowup::STATUS_CANCELLED],
            [LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED],
            [LeadFollowup::STATUS_CONFIRMED],
            [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED],
        ];

        foreach ($statuses as $leadStatuses) {
            $leadId = (string) Str::uuid();
            DB::table('leads')->insert([
                'id' => $leadId,
                'created_at' => $month->copy()->addDay(),
                'updated_at' => $month->copy()->addDay(),
            ]);

            foreach ($leadStatuses as $index => $status) {
                DB::table('lead_followups')->insert([
                    'id' => (string) Str::uuid(),
                    'lead_id' => $leadId,
                    'status' => $status,
                    'created_at' => $month->copy()->addDays($index + 1),
                    'updated_at' => $month->copy()->addDays($index + 1),
                ]);
            }
        }

        $response = $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.owner.dashboard'));
        $funnel = $response->viewData('funnel');

        $this->assertSame(4, $funnel['new']);
        $this->assertSame(0, $funnel['active']);
        $this->assertSame(3, $funnel['booked']);
        $this->assertSame(1, $funnel['partial']);
        $this->assertSame(1, $funnel['full']);
        $this->assertSame(1, $funnel['cancelled']);
    }

    public function test_operations_rides_exclude_cancelled_leads(): void
    {

    $this->travelTo(
    Carbon::parse('2026-11-18 10:00:00')
    );
        $this->stubHeavyCollaborators();

        foreach ([
            [now()->copy()->addHours(2), LeadFollowup::STATUS_CONFIRMED],
            [now()->copy()->addHours(3), LeadFollowup::STATUS_CANCELLED],
            [now()->copy()->addHours(24), LeadFollowup::STATUS_CONFIRMED],
        ] as [$rideDate, $status]) {
            $leadId = (string) Str::uuid();
            DB::table('leads')->insert([
                'id' => $leadId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('lead_followups')->insert([
                'id' => (string) Str::uuid(),
                'lead_id' => $leadId,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('lead_rides')->insert([
                'id' => (string) Str::uuid(),
                'lead_id' => $leadId,
                'from_date' => $rideDate,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('vouchers')->insert([
            'id' => (string) Str::uuid(),
            'lead_id' => $leadId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        }

        $response = $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.owner.dashboard'));
        $operations = $response->viewData('operations');

        $this->assertSame(1, $operations['rides_today']);
        $this->assertSame(2, $operations['rides_48h']);

        $this->travelBack();
    }

    /** T-057: reflect the Owner attendance calculation without altering application data. */
    private function ownerAttendanceAt(string $day): array
    {
        $service = (new \ReflectionClass(\App\Services\Owner\OwnerDashboardService::class))
            ->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'attendanceToday');

        return $method->invoke($service, Carbon::parse($day));
    }

    private function insertOwnerAttendance(
        string $userId,
        string $status,
        ?string $inTime = null,
        ?string $voidedAt = null,
        string $updated = '2026-11-17 10:09:04'
    ): void {
        DB::table('attendance_records')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'attendance_date' => '2026-11-16',
            'raw_status' => $status,
            'paycode' => null,
            'in_time' => $inTime,
            'correction_voided_at' => $voidedAt,
            'created_at' => $updated,
            'updated_at' => $updated,
        ]);
    }

    public function test_t057_actual_november_16_attendance_is_four_present_one_absent(): void
    {
        foreach ([['P','10:30:00'], ['P','10:45:00'], ['P','10:35:00'], ['A', null], ['P','10:33:00']] as $row) {
            $this->insertOwnerAttendance((string) Str::uuid(), $row[0], $row[1]);
        }

        $counts = $this->ownerAttendanceAt('2026-11-16');
        $this->assertSame(4, $counts['present']);
        $this->assertSame(1, $counts['absent']);
        $this->assertSame(0, $counts['leave']);
        $this->assertSame('available', $counts['state']);
    }

    public function test_t057_classifications_do_not_count_holidays_or_absent_with_in_time(): void
    {
        foreach ([
            ['P', null], ['MIS', null], ['A', '10:30:00'],
            ['CL', null], ['SL', null], ['WO', null], ['HLD', null],
        ] as $row) {
            $this->insertOwnerAttendance((string) Str::uuid(), $row[0], $row[1]);
        }

        $counts = $this->ownerAttendanceAt('2026-11-16');
        $this->assertSame(2, $counts['present']);
        $this->assertSame(1, $counts['absent']);
        $this->assertSame(2, $counts['leave']);
    }

    public function test_t057_voided_correction_does_not_override_effective_attendance(): void
    {
        $userId = (string) Str::uuid();
        $this->insertOwnerAttendance($userId, 'A', null, null, '2026-11-17 10:00:00');
        $this->insertOwnerAttendance($userId, 'P', '10:30:00', '2026-11-17 11:00:00', '2026-11-17 11:00:00');

        $counts = $this->ownerAttendanceAt('2026-11-16');
        $this->assertSame(0, $counts['present']);
        $this->assertSame(1, $counts['absent']);
    }

    public function test_t057_no_data_and_error_are_distinct_states(): void
    {
        $empty = $this->ownerAttendanceAt('2026-11-18');
        $this->assertSame('no_data', $empty['state']);

        Schema::drop('attendance_records');
        $error = $this->ownerAttendanceAt('2026-11-18');
        $this->assertSame('error', $error['state']);
    }

    public function test_t057_owner_view_shows_missing_attendance_instead_of_zero_counts(): void
    {
        $this->stubHeavyCollaborators();
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));
        try {
            $this->actingAs($this->makeUser('Owner', UserType::OWNER))
                ->get(route('admin.owner.dashboard'))
                ->assertOk()
                ->assertSee('No attendance data', false);
        } finally {
            $this->travelBack();
        }
    }

    public function test_invalid_month_is_rejected_and_dashboard_is_not_cached(): void
    {
        $this->stubHeavyCollaborators();
        $owner = $this->makeUser('Owner', UserType::OWNER);

        $this->actingAs($owner)
            ->get(route('admin.owner.dashboard', ['month' => '2026-13']))
            ->assertSessionHasErrors('month');

        $this->actingAs($owner)
            ->get(route('admin.owner.dashboard', ['month' => '2026-09']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewHas('month', function (Carbon $month) {
                return $month->format('Y-m') === '2026-09';
            });
    }

    /* ------------------------------------------------------------------ */
    /* Seeder idempotency (destructive seeder must keep Owner)             */
    /* ------------------------------------------------------------------ */

    public function test_user_type_seeder_keeps_owner_role_across_runs(): void
    {
        $originalEmail = getenv('OWNER_EMAIL');
        $originalPassword = getenv('OWNER_PASSWORD');
        putenv('OWNER_EMAIL=rahul-owner@example.test');
        putenv('OWNER_PASSWORD=owner-test-password');

        try {
            $this->seed(\Database\Seeders\UserTypeSeeder::class);
            $this->seed(\Database\Seeders\UserTypeSeeder::class);

            $ownerType = DB::table('user_types')->where('user_type', UserType::OWNER)->first();
            $this->assertNotNull($ownerType, 'Owner role must survive the seeder');

            $superAdmin = DB::table('user_types')->where('user_type', UserType::SUPER_ADMIN)->first();
            $this->assertSame($superAdmin->id, $ownerType->parent_id, 'Owner sits directly under Super Admin');

            $owner = DB::table('users')->where('user_type_id', $ownerType->id)->first();
            $this->assertNotNull($owner);
            $this->assertSame('rahul-owner@example.test', $owner->email);
            $this->assertTrue(Hash::check('owner-test-password', $owner->password));
        } finally {
            $this->restoreProcessEnvironment('OWNER_EMAIL', $originalEmail);
            $this->restoreProcessEnvironment('OWNER_PASSWORD', $originalPassword);
        }
    }

    public function test_seeder_updates_existing_owner_login_and_password(): void
    {
        $owner = $this->makeUser('Existing Owner', UserType::OWNER);
        $customRoleId = (string) Str::uuid();
        DB::table('user_types')->insert([
            'id' => $customRoleId,
            'user_type' => 'Custom legacy role',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->password = Hash::make('old-password');
        $owner->save();
        $originalEmail = getenv('OWNER_EMAIL');
        $originalPassword = getenv('OWNER_PASSWORD');
        putenv('OWNER_EMAIL=rahul-owner@example.test');
        putenv('OWNER_PASSWORD=new-owner-password');

        try {
            $this->seed(\Database\Seeders\OwnerAccountSeeder::class);

            $updatedOwner = DB::table('users')->where('id', $owner->id)->first();
            $this->assertSame('rahul-owner@example.test', $updatedOwner->email);
            $this->assertTrue(Hash::check('new-owner-password', $updatedOwner->password));
            $this->assertSame(1, DB::table('users')->where('user_type_id', $owner->user_type_id)->count());
            $this->assertTrue(DB::table('user_types')->where('id', $customRoleId)->exists());
        } finally {
            $this->restoreProcessEnvironment('OWNER_EMAIL', $originalEmail);
            $this->restoreProcessEnvironment('OWNER_PASSWORD', $originalPassword);
        }
    }

    public function test_seeder_refuses_to_take_over_an_email_owned_by_another_user(): void
    {
        $owner = $this->makeUser('Existing Owner', UserType::OWNER);
        $other = $this->makeUser('Different User', UserType::SALES_EXECUTIVE);
        $originalEmail = getenv('OWNER_EMAIL');
        $originalPassword = getenv('OWNER_PASSWORD');
        putenv('OWNER_EMAIL=' . $other->email);
        putenv('OWNER_PASSWORD=new-owner-password');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('OWNER_EMAIL is already assigned to a different user.');
            $this->seed(\Database\Seeders\UserTypeSeeder::class);
        } finally {
            $this->restoreProcessEnvironment('OWNER_EMAIL', $originalEmail);
            $this->restoreProcessEnvironment('OWNER_PASSWORD', $originalPassword);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function makeUser(string $name, string $role): User
    {
        $typeId = DB::table('user_types')->where('user_type', $role)->value('id');

        $user = new User([
            'name' => $name,
            'email' => Str::slug($name).'@example.test',
            'password' => 'secret',
            'user_type_id' => $typeId,
            'status' => 1,
        ]);
        $user->id = (string) Str::uuid();
        $user->save();

        return $user;
    }

    private function restoreProcessEnvironment(string $key, string|false $value): void
    {
        if ($value === false) {
            putenv($key);
            return;
        }

        putenv($key . '=' . $value);
    }

    private function stubHeavyCollaborators(): void
    {
        $accounts = $this->createMock(AccountsHomeService::class);
        $accounts->method('forMonth')->willReturn([
            'month' => now()->startOfMonth(),
            'pending' => [
                'payments' => 1, 'payment_amount' => 1000.0, 'payment_oldest' => now()->subDay(),
                'customer_refunds' => 0, 'customer_amount' => 0.0, 'customer_oldest' => null,
                'vendor_overdue' => 0, 'vendor_overdue_amount' => 0.0,
                'vendor_refunds' => 0, 'vendor_refund_amount' => 0.0,
            ],
            'invoices' => ['generated' => 0, 'finalized' => 0],
            'approval' => ['count' => 0, 'percent' => null, 'average_minutes' => null],
            'money' => ['collected' => 1000.0, 'vendor_paid' => 0.0, 'vendor_payments' => 0, 'customer_refunded' => 0.0, 'vendor_received' => 0.0, 'exposure' => 0.0, 'net' => 1000.0],
            'previous' => ['collected' => 500.0, 'vendor_paid' => 0.0, 'customer_refunded' => 0.0, 'vendor_received' => 0.0, 'net' => 500.0],
            'chart' => [], 'chartStart' => now()->subDays(13), 'chartEnd' => now(),
        ]);
        // Custom (multi-month) periods read cash for the whole range.
        $accounts->method('cashForPeriod')->willReturn(
            ['collected' => 3000.0, 'vendor_paid' => 0.0, 'vendor_payments' => 0, 'customer_refunded' => 0.0, 'vendor_received' => 0.0, 'net' => 3000.0]
        );
        $this->app->instance(AccountsHomeService::class, $accounts);

        $targets = $this->createMock(TargetResolverService::class);
        $targets->method('amountForUsers')->willReturn(0.0);
        $this->app->instance(TargetResolverService::class, $targets);

        $progress = $this->getMockBuilder(DashboardController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['calculateAchievedAmountForRepIds'])
            ->getMock();
        $progress->method('calculateAchievedAmountForRepIds')->willReturn(0.0);
        $this->app->instance(DashboardController::class, $progress);
    }

    private function seedRoles(): void
    {
        $roles = [
            'Super Admin' => null,
            'Admin' => 'Super Admin',
            'Owner' => 'Super Admin',
            'Senior Sales Manager' => 'Admin',
            'Sales Manager' => 'Senior Sales Manager',
            'Sales Executive' => 'Sales Manager',
            'Hr' => 'Admin',
        ];

        $ids = [];
        foreach ($roles as $role => $parent) {
            $id = (string) Str::uuid();
            $ids[$role] = $id;
            DB::table('user_types')->insert([
                'id' => $id,
                'user_type' => $role,
                'parent_id' => $parent ? $ids[$parent] : null,
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function createSchema(): void
    {
        Schema::create('user_types', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('user_type');
            $t->text('description')->nullable();
            $t->string('parent_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('address')->nullable();
            $t->string('contact_number')->nullable();
            $t->string('user_type_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('joining_date')->nullable();
            $t->timestamp('last_login')->nullable();
            $t->timestamps();
        });

        Schema::create('clients', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
        });

        Schema::create('leads', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('client_id')->nullable();
            $t->string('representative_user_id')->nullable();
            $t->text('product_ids')->nullable();
            $t->timestamps();
        });

        Schema::create('products', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('product');
        });

        Schema::create('lead_followups', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->integer('status')->default(0);
            $t->decimal('received_amount', 15, 2)->default(0);
            $t->decimal('total_amount', 15, 2)->default(0);
            $t->boolean('pricing_revision')->nullable();
            $t->text('service_details')->nullable();
            $t->timestamps();
        });

        Schema::create('payment_audit_trail', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_followup_id')->nullable();
            $t->integer('payment_status')->default(0);
            $t->decimal('paid_amount', 15, 2)->default(0);
            $t->timestamp('paid_date')->nullable();
            $t->timestamps();
        });

        Schema::create('lead_rides', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->timestamp('from_date')->nullable();
            $t->timestamps();
        });

        Schema::create('kpi_user_assignments', function (Blueprint $t) {
            $t->string('user_id');
            $t->boolean('active');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
        });

        Schema::create('operation_cases', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });

        Schema::create('attendance_records', function (Blueprint $t) {
            $t->timestamp('correction_voided_at')->nullable();
            $t->string('id')->primary();
            $t->string('user_id')->nullable();
            $t->timestamp('attendance_date')->nullable();
            $t->timestamp('in_time')->nullable();
            $t->string('paycode')->nullable();
            $t->string('raw_status')->nullable();
            $t->timestamps();
        });

        Schema::create('kpi_metric_snapshots', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->decimal('achievement_percent', 8, 2)->nullable();
            $t->timestamps();
        });

        Schema::create('sales_daily_updates', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('user_id')->nullable();
            $t->timestamp('update_date')->nullable();
            $t->timestamps();
        });

        Schema::create('email_lead_logs', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->timestamp('received_at')->nullable();
            // Matches 2026_09_08_190100_add_source_type_to_email_lead_logs_table.
            $t->string('source_type', 50)->default('email');
            $t->timestamps();
        });

        Schema::create('ivr_call_logs', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->timestamp('call_start_at')->nullable();
            $t->timestamps();
        });

       
    foreach (['whatsapp_lead_integrations', 'skyrack_lead_syncs'] as $table) {
        Schema::create($table, function (Blueprint $t) use ($table) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();

            if ($table === 'whatsapp_lead_integrations') {
                $t->text('payload')->nullable();
            }

            $t->timestamps();
        });
    }

        Schema::create('lead_chat_conversations', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->timestamp('last_message_at')->nullable();
            $t->timestamps();
        });

        Schema::create('lead_chat_messages', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('conversation_id')->nullable();
            $t->string('lead_id')->nullable();
            $t->text('body')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });

        Schema::create('lead_chat_tasks', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('conversation_id')->nullable();
            $t->string('lead_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });

        Schema::create('sales_executive_assignments', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('manager_id')->nullable();
            $t->string('sales_executive_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
        });

        Schema::create('whatsapp_ai_reply_batches', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->timestamps();
        });

        Schema::create('call_summary_integrations', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('status')->nullable();
            $t->timestamps();
        });

        Schema::create('lead_ai_scores', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });

       Schema::create('failed_jobs', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->string('connection')->nullable();
        $t->string('queue')->nullable();
        $t->text('payload')->nullable();
        $t->text('exception')->nullable();
        $t->timestamp('failed_at')->nullable();
    });

        Schema::create('lead_refunds', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_followup_id')->nullable();
            $t->decimal('refund_amount', 15, 2)->default(0);
            $t->integer('status')->default(0);
            $t->timestamps();
        });

        Schema::create('vendors', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
        });

        Schema::create('lead_vendor_payments', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->string('vendor_id')->nullable();
            $t->decimal('total_vendor_service_amount', 15, 2)->default(0);
            $t->decimal('vendor_payment_balance', 15, 2)->default(0);
            $t->decimal('vendor_refund_due', 15, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('vendor_payments', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_vendor_payment_id')->nullable();
            $t->integer('status')->default(0);
            $t->decimal('paid_amount', 15, 2)->default(0);
            $t->timestamp('paid_date')->nullable();
            $t->timestamps();
        });

        Schema::create('vendor_refunds', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_vendor_payment_id')->nullable();
            $t->string('status')->nullable();
            $t->decimal('refund_amount', 15, 2)->default(0);
            $t->timestamp('refund_date')->nullable();
            $t->timestamps();
        });

        Schema::create('vouchers', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->timestamps();
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('voucher_id')->nullable();
            $t->integer('status')->default(0);
            $t->timestamps();
        });
    }


public function test_owner_can_fetch_product_analytics(): void
{
    $owner = $this->makeUser(
        'Owner',
        UserType::OWNER
    );

    $this->actingAs($owner)
        ->getJson(route(
            'admin.owner.sales-by-product.data',
            [
                'month' => '2026-11',
                'scope' => 'company',
            ]
        ))
        ->assertOk()
        ->assertJsonStructure([
            'report' => [
                'total',
                'bookings',
                'received',
                'vendor_cost',
                'profit_amount',
                'profit_percentage',
                'total_leads',
                'booking_percentage',
                'rows',
            ],
            'period_label',
            'details_url',
        ]);
}

public function test_sales_executive_cannot_fetch_owner_product_analytics(): void
{
    $user = $this->makeUser(
        'Sales Executive',
        UserType::SALES_EXECUTIVE
    );

    $this->actingAs($user)
        ->getJson(route(
            'admin.owner.sales-by-product.data'
        ))
        ->assertForbidden();
}

public function test_product_analytics_rejects_invalid_custom_period(): void
{
    $owner = $this->makeUser(
        'Owner',
        UserType::OWNER
    );

    $this->actingAs($owner)
        ->getJson(route(
            'admin.owner.sales-by-product.data',
            [
                'period' => 'custom',
                'from_month' => '2026-11',
                'to_month' => '2026-10',
            ]
        ))
        ->assertStatus(422)
        ->assertJsonValidationErrors('to_month');

    foreach ([
        [['period' => 'custom', 'from_month' => '2026-13', 'to_month' => '2026-12'], 'from_month'],
        [['period' => 'custom', 'from_month' => '2026-10'], 'to_month'],
        [['period' => 'monthly', 'month' => '2026-1'], 'month'],
        [['period' => 'weekly'], 'period'],
    ] as [$input, $field]) {
        $this->actingAs($owner)
            ->getJson(route('admin.owner.sales-by-product.data', $input))
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);
    }
}

    public function test_reporting_period_defaults_to_current_month_with_only_monthly_and_custom(): void
    {
        $this->stubHeavyCollaborators();
        $owner = $this->makeUser('Period Owner', UserType::OWNER);

        $response = $this->actingAs($owner)->get(route('admin.owner.dashboard'))->assertOk();
        $period = $response->viewData('period');

        $this->assertSame('monthly', $period['period']);
        $this->assertSame(now()->format('Y-m'), $period['month']);
        $this->assertSame(config('app.timezone'), $period['start']->getTimezone()->getName());
        $response->assertSee('id="owner-period-filter"', false)
            ->assertSee('value="monthly" selected', false)
            ->assertSee('value="custom"', false)
            ->assertDontSee('value="quarterly"', false)
            ->assertDontSee('value="yearly"', false)
            ->assertSee('name="month" value="' . now()->format('Y-m') . '"', false)
            ->assertSee(now()->format('F Y'))
            ->assertSee('Scheduler heartbeat');
    }

    public function test_custom_period_includes_both_months_completely_and_keeps_links_in_sync(): void
    {
        $this->stubHeavyCollaborators();
        $owner = $this->makeUser('Custom Owner', UserType::OWNER);

        foreach ([
            '2026-06-30 23:59:59' => false,
            '2026-07-01 00:00:00' => true,
            '2026-08-31 23:59:59' => true,
            '2026-09-01 00:00:00' => false,
        ] as $createdAt => $included) {
            DB::table('leads')->insert([
                'id' => (string) Str::uuid(),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $query = ['period' => 'custom', 'from_month' => '2026-07', 'to_month' => '2026-08'];
        $response = $this->actingAs($owner)->get(route('admin.owner.dashboard', $query))->assertOk();
        $period = $response->viewData('period');

        $this->assertSame('2026-07-01 00:00:00', $period['start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-01 00:00:00', $period['end']->format('Y-m-d H:i:s'));
        $this->assertSame(2, $period['months']);
        $this->assertSame('Jul 2026 – Aug 2026', $period['label']);
        $this->assertSame(2, $response->viewData('sources')['total']);
        $this->assertSame(2, $response->viewData('funnel')['new']);
        $this->assertSame(['Jul 2026', 'Aug 2026'], $response->viewData('salesChart')['days']);
        // Multi-month cash comes from the range, not the first month alone.
        $this->assertEquals(3000.0, $response->viewData('health')['collected']);

        $pnl = e(route('admin.report.profit-loss', $query));
        $this->assertSame(3, substr_count($response->getContent(), 'href="' . $pnl . '"'));
        $response->assertSee('value="custom" selected', false)
            ->assertSee('name="from_month" value="2026-07"', false)
            ->assertSee('name="to_month" value="2026-08"', false)
            ->assertSee('Jul 2026 – Aug 2026')
            ->assertSee('vs previous 2 months');

        // Product sales widget and its drill-down carry the same period.
        $this->assertStringContainsString(
            e(route('admin.owner.sales-by-product', array_merge($query, ['scope' => 'company']))),
            $response->getContent()
        );

        $this->actingAs($owner)->get(route('admin.owner.dashboard', [
            'period' => 'custom', 'from_month' => '2026-09', 'to_month' => '2026-08',
        ]))->assertSessionHasErrors('to_month');
        $this->actingAs($owner)->get(route('admin.owner.dashboard', ['period' => 'yearly']))
            ->assertSessionHasErrors('period');
        $this->actingAs($owner)->get(route('admin.owner.dashboard', ['period' => 'custom', 'from_month' => '2026-07']))
            ->assertSessionHasErrors('to_month');
    }

    public function test_paid_product_analytics_reconciles_dashboard_details_and_team_scopes(): void
    {
        $this->stubHeavyCollaborators();
        $owner = $this->makeUser('Analytics Owner', UserType::OWNER);
        $manager = $this->makeUser('Analytics Manager', UserType::SALES_MANAGER);
        $product = (string) Str::uuid();
        $lead = (string) Str::uuid();
        $followup = (string) Str::uuid();

        DB::table('products')->insert(['id' => $product, 'product' => 'Analytics Flight']);
        DB::table('leads')->insert([
            'id' => $lead, 'representative_user_id' => $manager->id,
            'product_ids' => json_encode([$product]), 'created_at' => '2026-08-01 00:00:00',
        ]);
        DB::table('lead_followups')->insert([
            'id' => $followup, 'lead_id' => $lead, 'status' => 4,
            'received_amount' => 10000, 'total_amount' => 35000, 'created_at' => '2026-08-31 12:00:00',
        ]);
        $firstPayment = (string) Str::uuid();
        DB::table('payment_audit_trail')->insert([
            'id' => $firstPayment, 'lead_followup_id' => $followup,
            'payment_status' => 1, 'paid_amount' => 10000, 'paid_date' => '2026-08-31 23:59:59',
        ]);
        DB::table('lead_vendor_payments')->insert([
            'id' => (string) Str::uuid(), 'lead_id' => $lead, 'total_vendor_service_amount' => 25000,
        ]);

        $this->actingAs($owner);
        $expected = [
            'total' => 35000, 'bookings' => 1, 'received' => 10000, 'vendor_cost' => 25000,
            'profit_amount' => -15000, 'profit_percentage' => -150,
            'total_leads' => 1, 'booking_percentage' => 100,
        ];
        $base = ['month' => '2026-08', 'product' => 'product:'.$product];
        DB::enableQueryLog();
        try {
            $this->getJson(route('admin.owner.sales-by-product.data', $base))
                ->assertOk()->assertJson(['report' => $expected]);
            $queries = collect(DB::getQueryLog())->pluck('query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertFalse($queries->contains(fn ($sql) => str_contains($sql, 'sum("paid_amount") as aggregate')));
        $this->assertFalse($queries->contains(fn ($sql) => str_contains($sql, 'sum("refund_amount") as aggregate')));

        foreach ([
            ['scope' => 'company'],
            ['scope' => 'managers', 'manager_id' => $manager->id],
            ['scope' => 'people', 'person_id' => $manager->id],
        ] as $scope) {
            $params = $base + $scope;
            $json = $this->getJson(route('admin.owner.sales-by-product.data', $params))
                ->assertOk()->assertJson(['report' => $expected]);
            $this->get(route('admin.owner.dashboard', $params))->assertOk()
                ->assertViewHas('productReport', fn ($report) => array_intersect_key($report, $expected) == $expected)
                ->assertViewHas('health', fn ($health) => $health['booking_profit'] == 10000);
            $this->get($json->json('details_url'))->assertOk()
                ->assertViewHas('report', fn ($report) => array_intersect_key($report, $expected) == $expected)
                ->assertSee('Profit Amount')->assertSee('-15,000.00')->assertSee('-150.00%');
        }

        // Monthly and Custom (whole months, both included) reconcile to the same cohort.
        foreach ([
            ['period' => 'monthly', 'month' => '2026-08'],
            ['period' => 'custom', 'from_month' => '2026-08', 'to_month' => '2026-08'],
            ['period' => 'custom', 'from_month' => '2026-07', 'to_month' => '2026-08'],
        ] as $period) {
            $this->getJson(route('admin.owner.sales-by-product.data', $period))
                ->assertOk()->assertJson(['report' => $expected]);
            $this->get(route('admin.owner.dashboard', $period))->assertOk()
                ->assertViewHas('productReport', fn ($report) => array_intersect_key($report, $expected) == $expected)
                ->assertViewHas('health', fn ($health) => $health['booking_profit'] == 10000);
        }
        // Half-open boundary: a payment at 23:59:59 on 31 Aug is not in September.
        $this->getJson(route('admin.owner.sales-by-product.data', [
            'period' => 'custom', 'from_month' => '2026-09', 'to_month' => '2026-10',
        ]))->assertOk()->assertJson(['report' => ['bookings' => 0, 'received' => 0]]);

        // Quarterly and Yearly are no longer offered and are rejected.
        foreach ([
            ['period' => 'quarterly', 'year' => 2026, 'quarter' => 3],
            ['period' => 'yearly', 'year' => 2026],
        ] as $period) {
            $this->getJson(route('admin.owner.sales-by-product.data', $period))
                ->assertStatus(422)->assertJsonValidationErrors('period');
        }

        $executive = $this->makeUser('Analytics Executive', UserType::SALES_EXECUTIVE);
        $secondManager = $this->makeUser('Second Analytics Manager', UserType::SALES_MANAGER);
        foreach ([$manager, $secondManager] as $teamManager) {
            DB::table('sales_executive_assignments')->insert([
                'id' => (string) Str::uuid(), 'manager_id' => $teamManager->id,
                'sales_executive_id' => $executive->id, 'status' => 1,
            ]);
        }
        DB::table('leads')->where('id', $lead)->update(['representative_user_id' => $executive->id]);
        foreach ([
            ['scope' => 'managers'],
            ['scope' => 'managers', 'manager_id' => $manager->id],
            ['scope' => 'people', 'person_id' => $executive->id],
        ] as $scope) {
            $this->getJson(route('admin.owner.sales-by-product.data', $base + $scope))
                ->assertOk()->assertJson(['report' => $expected]);
        }
        $this->getJson(route('admin.owner.sales-by-product.data', $base + [
            'scope' => 'people', 'person_id' => $manager->id,
        ]))->assertOk()->assertJson(['report' => ['bookings' => 0, 'total_leads' => 0]]);
        DB::table('leads')->where('id', $lead)->update(['representative_user_id' => $manager->id]);

        DB::table('lead_followups')->where('id', $followup)->update(['status' => LeadFollowup::STATUS_RESCHEDULED]);
        DB::table('lead_vendor_payments')->where('lead_id', $lead)->update(['total_vendor_service_amount' => 27000]);
        $this->getJson(route('admin.owner.sales-by-product.data', $base))
            ->assertOk()->assertJson([
                'report' => ['total' => 35000, 'bookings' => 1, 'received' => 10000,
                    'vendor_cost' => 27000, 'profit_amount' => -17000, 'profit_percentage' => -170],
            ]);
        DB::table('lead_vendor_payments')->where('lead_id', $lead)->update(['total_vendor_service_amount' => 25000]);
        DB::table('lead_followups')->where('id', $followup)->update(['status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED]);

        DB::table('payment_audit_trail')->insert([
            'id' => (string) Str::uuid(), 'lead_followup_id' => $followup,
            'payment_status' => 1, 'paid_amount' => 25000, 'paid_date' => '2026-09-01 00:00:00',
        ]);
        $this->getJson(route('admin.owner.sales-by-product.data', $base))
            ->assertOk()->assertJson(['report' => ['total' => 35000, 'bookings' => 1, 'received' => 35000]]);
        $this->getJson(route('admin.owner.sales-by-product.data', ['month' => '2026-09']))
            ->assertOk()->assertJson(['report' => ['bookings' => 0, 'received' => 0]]);

        Schema::create('customer_payment_reversals', function (Blueprint $table) {
            $table->string('payment_audit_id');
        });
        DB::table('customer_payment_reversals')->insert(['payment_audit_id' => $firstPayment]);
        $this->getJson(route('admin.owner.sales-by-product.data', $base))
            ->assertOk()->assertJson(['report' => ['bookings' => 1, 'received' => 25000, 'profit_amount' => 0]]);
        $this->getJson(route('admin.owner.sales-by-product.data', ['month' => '2026-09']))
            ->assertOk()->assertJson(['report' => ['bookings' => 0]]);
        $this->assertSame(2, \App\Models\PaymentAuditTrail::withReversed()->where('lead_followup_id', $followup)->count());

        $otherProduct = (string) Str::uuid();
        DB::table('products')->insert(['id' => $otherProduct, 'product' => 'Second Flight']);
        foreach ([
            ['status' => 4, 'paid' => 5000, 'approval' => 1, 'reversed' => false],
            ['status' => 2, 'paid' => 5000, 'approval' => 1, 'reversed' => false],
            ['status' => 4, 'paid' => 0, 'approval' => 1, 'reversed' => false],
            ['status' => 4, 'paid' => 5000, 'approval' => 2, 'reversed' => false],
            ['status' => 4, 'paid' => 5000, 'approval' => 1, 'reversed' => true],
        ] as $scenario) {
            $otherLead = (string) Str::uuid();
            $otherFollowup = (string) Str::uuid();
            $otherPayment = (string) Str::uuid();
            DB::table('leads')->insert([
                'id' => $otherLead, 'product_ids' => json_encode([$product, $otherProduct]),
                'created_at' => '2026-07-31 23:59:59',
            ]);
            DB::table('lead_followups')->insert([
                'id' => $otherFollowup, 'lead_id' => $otherLead, 'status' => $scenario['status'],
                'total_amount' => 5000, 'created_at' => '2026-08-05 12:00:00',
            ]);
            DB::table('payment_audit_trail')->insert([
                'id' => $otherPayment, 'lead_followup_id' => $otherFollowup,
                'payment_status' => $scenario['approval'], 'paid_amount' => $scenario['paid'],
                'paid_date' => '2026-08-05 12:00:00',
            ]);
            if ($scenario['reversed']) {
                DB::table('customer_payment_reversals')->insert(['payment_audit_id' => $otherPayment]);
            }
        }

        $this->getJson(route('admin.owner.sales-by-product.data', ['month' => '2026-08']))
            ->assertOk()->assertJson([
                'report' => ['total' => 40000, 'bookings' => 2, 'total_leads' => 1, 'booking_percentage' => 200],
            ]);
        $this->getJson(route('admin.owner.sales-by-product.data', [
            'month' => '2026-08', 'scope' => 'people', 'person_id' => 'unassigned', 'product' => 'multiple',
        ]))->assertOk()->assertJson([
            'report' => ['total' => 5000, 'bookings' => 1, 'total_leads' => 0, 'booking_percentage' => null],
        ])->assertJsonFragment(['product' => 'Multiple products - unallocated']);
    }

    public function test_product_options_include_products_without_bookings_and_reject_unknown_keys(): void
    {
        $owner = $this->makeUser('Analytics Owner', UserType::OWNER);
        $product = (string) Str::uuid();
        DB::table('products')->insert(['id' => $product, 'product' => 'Unbooked Flight']);
        DB::table('leads')->insert([
            'id' => (string) Str::uuid(), 'product_ids' => json_encode([$product]),
            'created_at' => '2026-08-31 23:59:59',
        ]);

        $this->actingAs($owner)->getJson(route('admin.owner.sales-by-product.data', [
            'month' => '2026-08', 'product' => 'product:'.$product,
        ]))->assertOk()->assertJson([
            'report' => ['bookings' => 0, 'total_leads' => 1, 'profit_percentage' => null, 'booking_percentage' => 0],
        ])->assertJsonFragment(['key' => 'product:'.$product, 'product' => 'Unbooked Flight']);

        $this->getJson(route('admin.owner.sales-by-product.data', [
            'month' => '2026-08', 'product' => 'arbitrary:invalid',
        ]))->assertStatus(422);
    }
}
