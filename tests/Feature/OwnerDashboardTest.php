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
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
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

    public function test_owner_google_callback_redirects_to_owner_dashboard_even_with_intended_url(): void
    {
        $owner = $this->makeUser('Google Owner', UserType::OWNER);

        $this->fakeGoogleUser($owner->email);
        $this->get(route('google.callback'))
            ->assertRedirect(route('admin.owner.dashboard'));
        $this->assertAuthenticatedAs($owner);

        auth()->logout();
        $this->fakeGoogleUser(strtoupper($owner->email));
        $this->withSession(['url.intended' => url('/admin/rides/upcoming-ride')])
            ->get(route('google.callback'))
            ->assertRedirect(route('admin.owner.dashboard'));
        $this->assertAuthenticatedAs($owner);
    }

    public function test_google_callback_keeps_other_role_destinations_and_intended_url(): void
    {
        $cases = [
            ['Google Sales', UserType::SALES_EXECUTIVE, '/sales-dashboard'],
            ['Google Admin', UserType::ADMIN, '/admin/rides/upcoming-ride'],
            ['Google Hr', UserType::HR, '/admin/hr'],
        ];

        foreach ($cases as [$name, $role, $path]) {
            $user = $this->makeUser($name, $role);
            $this->fakeGoogleUser($user->email);
            $this->get(route('google.callback'))->assertRedirect(url($path));
            $this->assertAuthenticatedAs($user);
            auth()->logout();
        }

        $sales = User::where('email', 'google-sales@example.test')->firstOrFail();
        $this->fakeGoogleUser($sales->email);
        $this->withSession(['url.intended' => url('/admin/upcoming-follow-up')])
            ->get(route('google.callback'))
            ->assertRedirect(url('/admin/upcoming-follow-up'));
    }

    public function test_google_callback_rejects_unknown_inactive_and_unverified_accounts(): void
    {
        $inactive = $this->makeUser('Inactive Owner', UserType::OWNER);
        $inactive->forceFill(['status' => 0])->save();
        $owner = $this->makeUser('Unverified Owner', UserType::OWNER);

        foreach ([
            ['nobody@example.test', true],
            [$inactive->email, true],
            [$owner->email, false],
        ] as [$email, $verified]) {
            $this->fakeGoogleUser($email, $verified);
            $this->get(route('google.callback'))
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    public function test_google_redirect_sends_authenticated_owner_to_dashboard_and_guest_to_google(): void
    {
        $this->actingAs($this->makeUser('Signed In Owner', UserType::OWNER))
            ->get(route('google.login'))
            ->assertRedirect(route('admin.owner.dashboard'));

        auth()->logout();
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('scopes')->once()->with(['openid', 'profile', 'email'])->andReturnSelf();
        $provider->shouldReceive('with')->once()->with(['prompt' => 'select_account'])->andReturnSelf();
        $provider->shouldReceive('redirect')->once()->andReturn(redirect('https://accounts.google.com/o/oauth2/auth'));
        $this->swapGoogleProvider($provider);

        $this->get(route('google.login'))
            ->assertRedirect('https://accounts.google.com/o/oauth2/auth');
        $this->assertGuest();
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

    public function test_automation_card_without_monitoring_tables_is_unavailable_and_never_renders_failed_job_text(): void
    {
        // Failed jobs exist, but the monitoring tables are not installed: the
        // card must say "unavailable", never "0 failed" or "Healthy", and the
        // old failed_jobs dialog (raw exception parsing) is gone.
        $failures = [
            (string) new \RuntimeException('qa_message_marker'),
            "Illuminate\Queue\MaxAttemptsExceededException: qa_queue_message\nStack trace:\nqa_stack_marker",
            "qa_fake_identifier_token_00af814f\nqa_stack_marker",
            'sk-qa-prefix-28f4c0',
            '<script>qa_html_marker</script>',
        ];
        foreach ($failures as $index => $exception) {
            DB::table('failed_jobs')->insert([
                'connection' => 'database',
                'queue' => 'default',
                'payload' => 'qa_payload_marker',
                'exception' => $exception,
                'failed_at' => now()->addSeconds($index),
            ]);
        }
        $this->assertFalse(Schema::hasTable('queue_health_snapshots'));

        $response = $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.owner.dashboard'))
            ->assertOk()
            ->assertViewHas('automation', fn ($automation) => $automation['health']['state'] === 'not_migrated'
                && $automation['health']['queues'] === ['pending' => null, 'running' => null, 'retrying' => null, 'failed' => null]
                && $automation['health']['incidents']['open'] === null
                && !array_key_exists('failed_jobs', $automation)
                && !array_key_exists('failed_job_details', $automation)
                && !array_key_exists('heartbeat_stale', $automation))
            ->assertSee('Automation &amp; Queue Health', false)
            ->assertSee('Monitoring unavailable')
            ->assertSee('Scheduler heartbeat unavailable')
            ->assertSee(route('admin.automation-health.index'))
            ->assertDontSee('owner-failed-jobs-dialog', false)
            ->assertDontSee('all systems operational');

        $html = $response->getContent();
        preg_match('~<div class="ow-card s7 ow-ah".*?<h3 class="ow-ah-sub">~s', $html, $card);
        $this->assertNotEmpty($card);
        $this->assertStringContainsString('data-state="not_migrated"', $card[0]);
        foreach (['pending', 'running', 'retrying', 'failed', 'open_incidents', 'business_failures', 'recovered_today'] as $metric) {
            $this->assertMatchesRegularExpression('~data-ah-metric="'.$metric.'">\s*<span>[^<]+</span>\s*<b data-tnum>Unavailable</b>~', $card[0], $metric);
        }
        foreach (['default', 'google_chat'] as $worker) {
            $this->assertStringContainsString('data-ah-worker="'.$worker.'" data-status="unavailable"', $card[0]);
        }
        $this->assertDoesNotMatchRegularExpression('~<b data-tnum>0</b>~', $card[0], 'no false zero');
        foreach ([
            'qa_message_marker', 'qa_queue_message', 'qa_stack_marker', 'qa_payload_marker',
            'qa_fake_identifier_token_00af814f', 'sk-qa-prefix-28f4c0', 'qa_html_marker',
        ] as $marker) {
            $this->assertStringNotContainsString($marker, $html);
        }
    }

    public function test_automation_monitoring_failure_never_breaks_the_owner_dashboard(): void
    {
        $this->stubHeavyCollaborators();
        $this->app->bind(\App\Services\Automation\AutomationReportingService::class, function () {
            throw new \RuntimeException('qa_monitoring_boom');
        });

        $this->actingAs($this->makeUser('Owner', UserType::OWNER))
            ->get(route('admin.owner.dashboard'))
            ->assertOk()
            ->assertViewHas('automation', fn ($automation) => $automation['health']['state'] === 'error')
            ->assertSee('Health data unavailable')
            ->assertSee('Exceptional Dashboard')
            ->assertDontSee('qa_monitoring_boom');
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
            [now()->copy()->addHours(24), LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED],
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
        $this->assertSame(1, $operations['rides_48h']);

        $this->travelBack();
    }

    /**
     * T-057: the Owner attendance counts for one day, read through the
     * redesigned OwnerAttendanceService ("Yesterday" viewed the next day).
     */
    private function ownerAttendanceAt(string $day): array
    {
        $service = app(\App\Services\Owner\OwnerAttendanceService::class);
        $now = Carbon::parse($day . ' 10:00:00', 'Asia/Kolkata')->addDay();
        $report = $service->report($service->resolvePeriod(['period' => 'yesterday'], $now), [], false, 1, $now);

        return ($report['summary'] ?? []) + ['state' => $report['state']];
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
            $this->insertOwnerAttendance($this->makeUser("Attendance Person " . Str::random(6), UserType::SALES_EXECUTIVE)->id, $row[0], $row[1]);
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
            $this->insertOwnerAttendance($this->makeUser("Attendance Person " . Str::random(6), UserType::SALES_EXECUTIVE)->id, $row[0], $row[1]);
        }

        $counts = $this->ownerAttendanceAt('2026-11-16');
        $this->assertSame(2, $counts['present']);
        $this->assertSame(1, $counts['absent']);
        $this->assertSame(2, $counts['leave']);
    }

    public function test_t057_voided_correction_does_not_override_effective_attendance(): void
    {
        // One row per employee and date (unique index): a voided correction-created row is simply not counted.
        $this->insertOwnerAttendance($this->makeUser("Attendance Person " . Str::random(6), UserType::SALES_EXECUTIVE)->id, 'A', null, null, '2026-11-17 10:00:00');
        $this->insertOwnerAttendance($this->makeUser("Attendance Person " . Str::random(6), UserType::SALES_EXECUTIVE)->id, 'P', '10:30:00', '2026-11-17 11:00:00', '2026-11-17 11:00:00');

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

    /* ------------------------------------------------------------------ */
    /* T-057 redesign: monthly card, periods, states, filters, access       */
    /* ------------------------------------------------------------------ */

    private function attendanceOn(string $userId, string $date, ?string $status, ?string $inTime = null, ?string $voidedAt = null, string $updated = '2026-11-17 10:00:00'): void
    {
        DB::table('attendance_records')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'attendance_date' => $date,
            'raw_status' => $status,
            'paycode' => null,
            'in_time' => $inTime,
            'correction_voided_at' => $voidedAt,
            'created_at' => $updated,
            'updated_at' => $updated,
        ]);
    }

    private function attendanceReport(array $input, string $now = '2026-11-18 10:00:00', array $filters = [], int $page = 1): array
    {
        $service = app(\App\Services\Owner\OwnerAttendanceService::class);
        $at = Carbon::parse($now, 'Asia/Kolkata');

        return $service->report($service->resolvePeriod($input, $at), $filters, true, $page, $at);
    }

    private function assertAttendanceRejected(array $input, string $now = '2026-11-18 10:00:00'): void
    {
        try {
            app(\App\Services\Owner\OwnerAttendanceService::class)->resolvePeriod($input, Carbon::parse($now, 'Asia/Kolkata'));
            $this->fail('Expected a validation error for ' . json_encode($input));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
    }

    public function test_t057_month_card_counts_employee_days_with_approved_rules(): void
    {
        $sales = $this->makeUser('Sam Sales', UserType::SALES_EXECUTIVE);
        $hr = $this->makeUser('Hana Hr', UserType::HR);
        foreach ([['2026-11-02', 'P'], ['2026-11-03', 'A'], ['2026-11-04', 'CL'], ['2026-11-05', 'WO'],
            ['2026-11-06', 'HLD'], ['2026-11-07', 'HD'], ['2026-11-08', 'POW'], ['2026-11-09', 'XYZ']] as [$date, $status]) {
            $this->attendanceOn($sales->id, $date, $status);
        }
        $this->attendanceOn($hr->id, '2026-10-31', 'P'); // previous month: excluded
        $this->attendanceOn($hr->id, '2026-11-02', 'P');
        $this->attendanceOn($hr->id, '2026-11-03', 'MIS');
        $this->attendanceOn($hr->id, '2026-11-17', '', '10:31:00'); // blank status: ignored by the KPI rule => unclassified
        $this->attendanceOn($hr->id, '2026-11-19', 'P'); // future date: never counted

        $card = app(\App\Services\Owner\OwnerAttendanceService::class)
            ->currentMonthCard(Carbon::parse('2026-11-18 10:00:00', 'Asia/Kolkata'));

        $this->assertSame('available', $card['state']);
        $this->assertSame('2026-11-01', $card['period']['from']);
        $this->assertSame('2026-11-18', $card['period']['to']);
        $this->assertSame(3, $card['summary']['present']); // 2 Nov (Sam), 2 + 3 Nov (Hana)
        $this->assertSame(1, $card['summary']['absent']);
        $this->assertSame(1, $card['summary']['leave']);
        $this->assertSame(1, $card['summary']['half_day']);
        $this->assertSame(2, $card['summary']['weekly_off']); // WO + POW
        $this->assertSame(1, $card['summary']['holiday']);
        $this->assertSame(2, $card['summary']['other']); // XYZ + blank status
        $this->assertSame(0, $card['summary']['off_day_worked']);
        $this->assertSame(11, $card['summary']['recorded']);
        $this->assertSame(75.0, $card['summary']['percentage']); // 3 / (3 + 1), leave excluded
        $this->assertSame('2026-11-19', $card['latest_available_date']);
    }

    public function test_t057_duplicate_rows_are_rejected_and_voided_excluded(): void
    {
        $user = $this->makeUser('Dup Person', UserType::SALES_EXECUTIVE);
        $this->attendanceOn($user->id, '2026-11-10', 'P', '10:30:00', null, '2026-11-12 09:00:00');
        $this->attendanceOn($user->id, '2026-11-11', 'P', '10:30:00', '2026-11-13 09:00:00', '2026-11-13 09:00:00');
        $this->attendanceOn($user->id, '2026-11-12', 'A', null, null, '2026-11-12 08:00:00');

        $report = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-11']);

        $this->assertSame(2, $report['summary']['recorded']);
        $this->assertSame(1, $report['summary']['present']);
        $this->assertSame(1, $report['summary']['absent']);  // 11 Nov: voided P ignored

        // One row per employee and date (attendance_user_date_unique).
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->attendanceOn($user->id, '2026-11-10', 'A');
    }

    public function test_t057_yesterday_without_data_awaits_import_and_never_substitutes(): void
    {
        $user = $this->makeUser('Late Import', UserType::SALES_EXECUTIVE);
        $this->attendanceOn($user->id, '2026-11-15', 'P', '10:30:00');

        $report = $this->attendanceReport(['period' => 'yesterday']);

        $this->assertSame('2026-11-17', $report['period']['from']);
        $this->assertSame('2026-11-17', $report['period']['to']);
        $this->assertSame('awaiting_import', $report['state']);
        $this->assertNull($report['summary']); // never 0/0/0
        $this->assertSame('2026-11-15', $report['latest_available_date']);
        $this->assertStringContainsString('15 Nov 2026', $report['message']);

        $this->attendanceOn($user->id, '2026-11-17', 'A');
        $available = $this->attendanceReport(['period' => 'yesterday']);
        $this->assertSame('available', $available['state']);
        $this->assertSame(1, $available['summary']['absent']);
    }

    public function test_t057_partial_and_no_data_states(): void
    {
        $user = $this->makeUser('Partial Person', UserType::SALES_EXECUTIVE);
        $this->attendanceOn($user->id, '2026-11-10', 'P', '10:30:00');

        $partial = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame('partial', $partial['state']);
        $this->assertStringContainsString('10 Nov 2026', $partial['message']);

        $older = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-09']);
        $this->assertSame('no_data', $older['state']);
        $this->assertNull($older['summary']);

        $complete = $this->attendanceReport(['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-10']);
        $this->assertSame('available', $complete['state']);
    }

    public function test_t057_weekly_monthly_and_yearly_boundaries(): void
    {
        $user = $this->makeUser('Boundary Person', UserType::SALES_EXECUTIVE);
        foreach (['2023-12-31', '2024-01-01', '2024-02-29', '2024-12-31', '2025-01-01',
            '2026-09-30', '2026-10-01', '2026-10-31', '2026-11-01', '2026-11-15', '2026-11-16', '2026-11-18'] as $date) {
            $this->attendanceOn($user->id, $date, 'P', '10:30:00');
        }

        $week = $this->attendanceReport(['period' => 'weekly', 'week' => '2026-11-18']);
        $this->assertSame(['2026-11-16', '2026-11-18', '2026-11-22'], [$week['period']['from'], $week['period']['to'], $week['period']['calendar_to']]);
        $this->assertSame(2, $week['summary']['recorded']); // Sun 15 Nov excluded; Mon 16 + Wed 18
        $this->assertSame('2026-11-09', $week['period']['prev']);
        $this->assertNull($week['period']['next']);

        $previousWeek = $this->attendanceReport(['period' => 'weekly', 'week' => '2026-11-15']);
        $this->assertSame(['2026-11-09', '2026-11-15'], [$previousWeek['period']['from'], $previousWeek['period']['to']]);
        $this->assertSame(1, $previousWeek['summary']['recorded']);

        $october = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-10']);
        $this->assertSame(['2026-10-01', '2026-10-31'], [$october['period']['from'], $october['period']['to']]);
        $this->assertSame(2, $october['summary']['recorded']);
        $this->assertSame('2026-11', $october['period']['next']);

        $leap = $this->attendanceReport(['period' => 'yearly', 'year' => '2024']);
        $this->assertSame(['2024-01-01', '2024-12-31'], [$leap['period']['from'], $leap['period']['to']]);
        $this->assertSame(3, $leap['summary']['recorded']); // 1 Jan, 29 Feb, 31 Dec

        $current = $this->attendanceReport(['period' => 'yearly']);
        $this->assertSame(['2026-01-01', '2026-11-18'], [$current['period']['from'], $current['period']['to']]);
        $this->assertNull($current['period']['next']);
    }

    public function test_t057_period_validation_rejects_bad_and_future_input(): void
    {
        $this->assertAttendanceRejected(['period' => 'daily']);
        $this->assertAttendanceRejected(['period' => 'custom', 'from' => '2026-11-10']);
        $this->assertAttendanceRejected(['period' => 'custom', 'from' => '2026-11-12', 'to' => '2026-11-10']);
        $this->assertAttendanceRejected(['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-19']);
        $this->assertAttendanceRejected(['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-01']);
        $this->assertAttendanceRejected(['period' => 'custom', 'from' => '2024-01-01', 'to' => '2026-11-01']);
        $this->assertAttendanceRejected(['period' => 'monthly', 'month' => '2026-12']);
        $this->assertAttendanceRejected(['period' => 'monthly', 'month' => '2026-13']);
        $this->assertAttendanceRejected(['period' => 'yearly', 'year' => '2027']);
        $this->assertAttendanceRejected(['period' => 'weekly', 'week' => '2026-11-23']);

        $leapDay = app(\App\Services\Owner\OwnerAttendanceService::class)
            ->resolvePeriod(['period' => 'custom', 'from' => '2024-02-29', 'to' => '2024-02-29'], Carbon::parse('2026-11-18 10:00:00', 'Asia/Kolkata'));
        $this->assertSame('2024-02-29', $leapDay['from']);
    }

    public function test_t057_employee_department_filters_and_pagination(): void
    {
        $sales = $this->makeUser('Alpha Sales', UserType::SALES_EXECUTIVE);
        $hr = $this->makeUser('Beta Hr', UserType::HR);
        $this->attendanceOn($sales->id, '2026-11-02', 'P', '10:30:00');
        $this->attendanceOn($sales->id, '2026-11-03', 'A');
        $this->attendanceOn($hr->id, '2026-11-02', 'P', '10:30:00');
        for ($i = 0; $i < 26; $i++) {
            $this->attendanceOn($this->makeUser('Zed Person ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), UserType::SALES_EXECUTIVE)->id, '2026-11-04', 'P', '10:30:00');
        }

        $all = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame(28, $all['employees']['total']);
        $this->assertSame(2, $all['employees']['last_page']);
        $this->assertCount(25, $all['employees']['rows']);
        $this->assertSame('Alpha Sales', $all['employees']['rows'][0]['name']);
        $this->assertSame('Sales', $all['employees']['rows'][0]['department']);
        $this->assertSame(50.0, $all['employees']['rows'][0]['percentage']);
        $this->assertSame(29, $all['employees']['totals']['recorded']);

        $page2 = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-11'], '2026-11-18 10:00:00', [], 2);
        $this->assertCount(3, $page2['employees']['rows']);
        $this->assertSame(29, $page2['employees']['totals']['recorded']); // totals cover every page

        $hrOnly = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-11'], '2026-11-18 10:00:00', ['department' => 'hr']);
        $this->assertSame(1, $hrOnly['employees']['total']);
        $this->assertSame('Beta Hr', $hrOnly['employees']['rows'][0]['name']);
        $this->assertSame(1, $hrOnly['summary']['recorded']);

        $one = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-11'], '2026-11-18 10:00:00', ['employee' => $sales->id]);
        $this->assertSame(['present' => 1, 'absent' => 1], array_intersect_key($one['summary'], ['present' => 0, 'absent' => 0]));

        $none = $this->attendanceReport(['period' => 'monthly', 'month' => '2026-11'], '2026-11-18 10:00:00', ['employee' => $sales->id, 'department' => 'hr']);
        $this->assertSame('no_data', $none['state']);
        $this->assertSame(0, $none['employees']['total']);

        $this->assertContains(['key' => 'hr', 'label' => 'HR'], $all['filters']['departments']);
    }

    public function test_t057_attendance_data_endpoint_is_owner_only_and_validated(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));
        try {
            $this->getJson(route('admin.owner.attendance.data'))->assertStatus(401);
            $this->actingAs($this->makeUser('Sales Person', UserType::SALES_EXECUTIVE))
                ->getJson(route('admin.owner.attendance.data'))->assertForbidden();
            $this->actingAs($this->makeUser('Hr Person', UserType::HR))
                ->getJson(route('admin.owner.attendance.data'))->assertForbidden();

            $owner = $this->makeUser('Owner Person', UserType::OWNER);
            $worker = $this->makeUser('Worker Bee', UserType::SALES_EXECUTIVE);
            $this->attendanceOn($worker->id, '2026-11-17', 'P', '10:30:00');

            $this->actingAs($owner)
                ->getJson(route('admin.owner.attendance.data', ['period' => 'monthly', 'month' => '2026-11']))
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('state', 'available')
                ->assertJsonPath('summary.present', 1)
                ->assertJsonPath('summary.percentage', 100)
                ->assertJsonPath('employees.rows.0.name', 'Worker Bee');

            $this->actingAs($owner)
                ->getJson(route('admin.owner.attendance.data', ['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-30']))
                ->assertStatus(422)->assertJsonValidationErrors('to');
            $this->actingAs($owner)
                ->getJson(route('admin.owner.attendance.data', ['period' => 'monthly', 'department' => 'finance']))
                ->assertStatus(422)->assertJsonValidationErrors('department');

            Schema::drop('attendance_records');
            $this->actingAs($owner)
                ->getJson(route('admin.owner.attendance.data'))
                ->assertStatus(503)
                ->assertJsonPath('state', 'error')
                ->assertJsonPath('summary', null);
        } finally {
            $this->travelBack();
        }
    }

    public function test_t057_owner_view_renders_monthly_donut_card_and_lazy_dialog(): void
    {
        $this->stubHeavyCollaborators();
        $worker = $this->makeUser('Card Worker', UserType::HR);
        $this->attendanceOn($worker->id, '2026-11-16', 'P', '10:30:00');
        $this->attendanceOn($worker->id, '2026-11-17', 'A');
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));
        try {
            $this->actingAs($this->makeUser('Owner', UserType::OWNER))
                ->get(route('admin.owner.dashboard'))
                ->assertOk()
                ->assertSee('Attendance &mdash; This Month', false)
                ->assertSee('November 2026')
                ->assertSee('50%')
                ->assertSee('View details')
                ->assertSee('Latest available attendance: <b>17 Nov 2026</b>', false)
                ->assertSee("Today's attendance is normally received tomorrow.")
                ->assertSee('id="owner-attendance-dialog"', false)
                ->assertSee(route('admin.owner.attendance.data'), false)
                ->assertSee('owner-attendance.js', false)
                ->assertDontSee('Card Worker') // employee rows load only when the dialog opens
                ->assertDontSee('Attendance today');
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

    private function fakeGoogleUser(string $email, bool $verified = true): void
    {
        $googleUser = (new GoogleUser())
            ->setRaw(['email' => $email, 'email_verified' => $verified])
            ->map(['email' => $email]);

        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn($googleUser);
        $this->swapGoogleProvider($provider);
    }

    private function swapGoogleProvider($provider): void
    {
        // A fresh factory per call, so successive fakes do not stack.
        $factory = Mockery::mock(\Laravel\Socialite\Contracts\Factory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        Socialite::swap($factory);
    }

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
            $t->timestamp('cancelled_at')->nullable();
            $t->boolean('is_tba')->nullable()->default(false);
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
            $t->unique(['user_id', 'attendance_date']); // attendance_user_date_unique in production
        });

        // Read by the KPI attendance resolver (shift policy evidence), which the Owner attendance now reuses.
        Schema::create('attendance_shift_policies', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name', 150);
            $t->time('start_time');
            $t->time('end_time')->nullable();
            $t->unsignedSmallInteger('grace_minutes')->default(0);
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('attendance_user_shift_assignments', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('user_id');
            $t->string('shift_policy_id');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->boolean('is_active')->default(true);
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

    public function test_average_booking_value_uses_final_chargeable_amount_per_eligible_booking(): void
    {
        $this->stubHeavyCollaborators();
        $owner = $this->makeUser('Average Owner', UserType::OWNER);
        $rep = $this->makeUser('Average Rep', UserType::SALES_EXECUTIVE);
        $product = (string) Str::uuid();
        DB::table('products')->insert(['id' => $product, 'product' => 'Average Flight']);

        // Booking A: 35,000 chargeable, 10% fees -> Sales Amount 31,500, rule E eligible.
        // Booking B: 15,000 chargeable, no fees  -> Sales Amount 15,000, rule E eligible.
        // Booking C: 20,000 with a refunded (status 2) 6,000 customer refund -> shared Sales Amount
        //            14,000, but excluded from the Owner eligible booking summary (rule E).
        foreach ([[35000, 10, 20000, 0], [15000, 0, 9000, 0], [20000, 0, 5000, 6000]] as [$total, $fees, $vendor, $refund]) {
            $lead = (string) Str::uuid();
            $followup = (string) Str::uuid();
            DB::table('leads')->insert([
                'id' => $lead, 'representative_user_id' => $rep->id,
                'product_ids' => json_encode([$product]), 'created_at' => '2026-08-01 00:00:00',
            ]);
            DB::table('lead_followups')->insert([
                'id' => $followup, 'lead_id' => $lead, 'status' => 4, 'received_amount' => 5000,
                'total_amount' => $total, 'created_at' => '2026-08-10 12:00:00',
                'service_details' => json_encode([['type' => 'service', 'final_amount' => $total, 'fees_percent' => $fees]]),
            ]);
            DB::table('payment_audit_trail')->insert([
                'id' => (string) Str::uuid(), 'lead_followup_id' => $followup,
                'payment_status' => 1, 'paid_amount' => 5000, 'paid_date' => '2026-08-10 10:00:00',
            ]);
            DB::table('lead_vendor_payments')->insert([
                'id' => (string) Str::uuid(), 'lead_id' => $lead, 'total_vendor_service_amount' => $vendor,
            ]);
            if ($refund > 0) {
                DB::table('lead_refunds')->insert([
                    'id' => (string) Str::uuid(), 'lead_followup_id' => $followup,
                    'refund_amount' => $refund, 'status' => 2,
                ]);
            }
        }

        $this->actingAs($owner);
        $expected = [
            // Shared Sales Summary: all three bookings.
            'total' => 60500, 'sales_bookings' => 3,
            // Owner Eligible Booking Summary (rule E): bookings A and B.
            'bookings' => 2, 'chargeable_amount' => 50000, 'vendor_cost' => 29000, 'profit_amount' => 21000,
            'received' => 10000,
        ];
        foreach ([
            ['scope' => 'company'],
            ['scope' => 'people', 'person_id' => $rep->id],
            ['scope' => 'company', 'product' => 'product:'.$product],
        ] as $filters) {
            $query = array_merge(['month' => '2026-08'], $filters);
            $this->getJson(route('admin.owner.sales-by-product.data', $query))->assertOk()
                ->assertJson(['report' => $expected + ['rows' => [['count' => 3, 'eligible_count' => 2, 'amount' => 60500, 'share' => 100]]]]);

            $html = $this->get(route('admin.owner.sales-by-product', $query))->assertOk()->getContent();
            $this->assertMatchesRegularExpression(
                '/data-average-booking-value>\s*&#8377;25,000\.00\s*</',
                $html,
                'Average Booking Value = 50,000 eligible chargeable / 2 eligible bookings'
            );
            $this->assertStringNotContainsString('23,250.00', $html, 'not Sales Amount / bookings');
            $this->assertMatchesRegularExpression('/Eligible Distinct Bookings<\/span>\s*<strong data-eligible-bookings>\s*2\s*</', $html);
            $this->assertStringContainsString('<th>Sales Bookings</th>', $html);
        }

        // The dashboard headline and its product card read the same populations as the details page.
        $dashboard = $this->get(route('admin.owner.dashboard', ['month' => '2026-08']))->assertOk();
        $this->assertSame(2, $dashboard->viewData('health')['active_bookings']);
        $this->assertEquals(21000, $dashboard->viewData('health')['booking_profit']);
        $this->assertEquals(60500, $dashboard->viewData('productReport')['total']);
        $this->assertSame(2, $dashboard->viewData('productReport')['bookings']);
        $this->assertSame(3, $dashboard->viewData('productReport')['sales_bookings']);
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
        // Approved Owner rules: Booking Profit = chargeable 35,000 - vendor 25,000 (independent of the
        // 10,000 collected); Sales Amount = booking value less fees (none configured); margin on chargeable.
        $expected = [
            'total' => 35000, 'bookings' => 1, 'received' => 10000, 'vendor_cost' => 25000,
            'profit_amount' => 10000, 'profit_percentage' => 28.57, 'chargeable_amount' => 35000,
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
                ->assertViewHas('health', fn ($health) => $health['booking_profit'] == 10000)
                ->assertViewHas('salesChart', fn ($chart) => array_sum($chart['company']) == 35000);
            $this->get($json->json('details_url'))->assertOk()
                ->assertViewHas('report', fn ($report) => array_intersect_key($report, $expected) == $expected)
                ->assertSee('Profit Amount')->assertSee('10,000.00')->assertSee('28.57%');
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
                    'vendor_cost' => 27000, 'profit_amount' => 8000, 'profit_percentage' => 22.86],
            ]);
        DB::table('lead_vendor_payments')->where('lead_id', $lead)->update(['total_vendor_service_amount' => 25000]);
        DB::table('lead_followups')->where('id', $followup)->update(['status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED]);

        DB::table('payment_audit_trail')->insert([
            'id' => (string) Str::uuid(), 'lead_followup_id' => $followup,
            'payment_status' => 1, 'paid_amount' => 25000, 'paid_date' => '2026-09-01 00:00:00',
        ]);
        $this->getJson(route('admin.owner.sales-by-product.data', $base))
            ->assertOk()->assertJson(['report' => ['total' => 35000, 'profit_amount' => 10000, 'bookings' => 1, 'received' => 35000]]);
        $this->getJson(route('admin.owner.sales-by-product.data', ['month' => '2026-09']))
            ->assertOk()->assertJson(['report' => ['bookings' => 0, 'received' => 0]]);

        Schema::create('customer_payment_reversals', function (Blueprint $table) {
            $table->string('payment_audit_id');
        });
        DB::table('customer_payment_reversals')->insert(['payment_audit_id' => $firstPayment]);
        $this->getJson(route('admin.owner.sales-by-product.data', $base))
            ->assertOk()->assertJson(['report' => ['bookings' => 1, 'received' => 25000, 'profit_amount' => 10000]]);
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
                // Cancelled with an effective payment and no customer refund now counts (rule E).
                'report' => ['total' => 45000, 'bookings' => 3, 'total_leads' => 1, 'booking_percentage' => 300],
            ]);
        $this->getJson(route('admin.owner.sales-by-product.data', [
            'month' => '2026-08', 'scope' => 'people', 'person_id' => 'unassigned', 'product' => 'multiple',
        ]))->assertOk()->assertJson([
            'report' => ['total' => 10000, 'bookings' => 2, 'total_leads' => 0, 'booking_percentage' => null],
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
