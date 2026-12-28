<?php

namespace Tests\Unit;

use App\Http\Controllers\ClientController;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\UserType;
use App\Services\ActiveLeadService;
use App\Services\LeadStatusTransitionService;
use App\Models\PaymentAuditTrail;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LeadVisibilityAndDuplicateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        DB::purge('sqlite');
        DB::reconnect('sqlite');
        Cache::flush();

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_view_leads_includes_manual_ride_lead_without_service_ids(): void
    {
        $superAdmin = $this->createUser(UserType::SUPER_ADMIN, 'Super Admin');
        $lead = $this->createLeadWithClient([
            'name' => 'Anup Agrawal',
            'contact_number' => '+91-9437938761',
        ], [
            'representative_user_id' => $superAdmin->id,
            'service_ids' => null,
            'product_ids' => [(string) Str::uuid()],
        ]);

        DB::table('lead_rides')->insert([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'from_date' => now()->addDay(),
            'to_date' => now()->addDay()->addHour(),
            'from_place' => 'Gangtok',
            'to_place' => 'Bagdogra',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($superAdmin);

        $view = app(ClientController::class)->index(
            Request::create('/admin/lead', 'GET', ['search' => '9437938761'])
        );

        $visibleLeadIds = $view
            ->getData()['leads']
            ->pluck('id')
            ->all();

        $this->assertContains($lead->id, $visibleLeadIds);
    }

    public function test_admin_can_filter_unassigned_leads_with_na_staff_filter(): void
    {
        $superAdmin = $this->createUser(UserType::SUPER_ADMIN, 'Super Admin');
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');

        $unassignedLead = $this->createLeadWithClient([
            'name' => 'Unassigned Customer',
            'contact_number' => '+91-9437938700',
        ], [
            'representative_user_id' => null,
        ]);

        $this->createLeadWithClient([
            'name' => 'Assigned Customer',
            'contact_number' => '+91-9437938701',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);

        $this->actingAs($superAdmin);

        $view = app(ClientController::class)->index(
            Request::create('/admin/lead', 'GET', [
                'representative_user_id' => 'na',
            ])
        );

        $data = $view->getData();
        $visibleLeadIds = $data['leads']
            ->pluck('id')
            ->all();

        $this->assertSame([$unassignedLead->id], $visibleLeadIds);
        $this->assertTrue($data['canFilterUnassignedLeads']);
    }

    public function test_initiated_lead_blocks_duplicate_active_lead_lookup(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Anup Agrawal',
            'contact_number' => '+91-9437938761',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);

        LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Initial lead created',
            'followed_by' => $salesperson->id,
            'status' => 0,
        ]);

        $foundLead = app(ActiveLeadService::class)
            ->findByPhone('+91-9437938761');

        $this->assertNotNull($foundLead);
        $this->assertSame($lead->id, $foundLead->id);
    }

    public function test_full_payment_received_lead_blocks_duplicate_active_lead_lookup(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Paid Lead Customer',
            'contact_number' => '+91-9437938762',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);

        LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Full payment received',
            'followed_by' => $salesperson->id,
            'status' => 3,
        ]);

        $foundLead = app(ActiveLeadService::class)
            ->findByPhone('+91-9437938762');

        $this->assertNotNull($foundLead);
        $this->assertSame($lead->id, $foundLead->id);
    }

    public function test_cancelled_and_confirmed_leads_do_not_block_duplicate_active_lead_lookup(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $cancelledLead = $this->createLeadWithClient([
            'name' => 'Cancelled Lead Customer',
            'contact_number' => '+91-9437938763',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);

        LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $cancelledLead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Lead cancelled',
            'followed_by' => $salesperson->id,
            'status' => 2,
        ]);

        $confirmedLead = $this->createLeadWithClient([
            'name' => 'Confirmed Lead Customer',
            'contact_number' => '+91-9437938764',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);

        LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $confirmedLead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Ride confirmed',
            'followed_by' => $salesperson->id,
            'status' => 5,
        ]);

        $this->assertNull(
            app(ActiveLeadService::class)
                ->findByPhone('+91-9437938763')
        );
        $this->assertNull(
            app(ActiveLeadService::class)
            ->findByPhone('+91-9437938764')
        );
    }

    public function test_sales_and_close_followup_keep_the_same_lead_for_new_inbound_activity(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Open Follow-up Customer',
            'contact_number' => '+91-9437938767',
        ], ['representative_user_id' => $salesperson->id]);

        LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'followup_note' => 'Payment approved',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_APPROVED,
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);
        LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'followup_note' => 'Close for now',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_CLOSE_FOLLOW_UP,
        ]);

        $this->assertSame(
            $lead->id,
            app(ActiveLeadService::class)->findByPhone('9437938767')->id
        );
        $this->assertSame(
            LeadFollowup::STATUS_APPROVED,
            app(LeadStatusTransitionService::class)->displayedBusinessStatus($lead)
        );
    }

    public function test_approved_payment_permanently_limits_sales_status_choices(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Approved Payment Customer',
            'contact_number' => '+91-9437938768',
        ], ['representative_user_id' => $salesperson->id]);
        $followup = LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'followup_note' => 'Partial payment received',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
        ]);
        PaymentAuditTrail::create([
            'id' => (string) Str::uuid(),
            'lead_followup_id' => $followup->id,
            'paid_amount' => 1000,
            'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
        ]);

        $service = app(LeadStatusTransitionService::class);

        $this->assertTrue($service->hasApprovedPayment($lead));
        $this->assertSame([
            LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
            LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
            LeadFollowup::STATUS_SALES_FOLLOW_UP,
            LeadFollowup::STATUS_CLOSE_FOLLOW_UP,
        ], $service->allowedSalesStatuses($lead));

        try {
            $service->assertManualTransition(
                $lead,
                $salesperson,
                LeadFollowup::STATUS_CANCELLED,
                'Customer requested cancellation',
                null
            );
            $this->fail('Sales cancellation must be blocked after payment approval.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
    }

    public function test_status_labels_include_ride_completed_and_followup_actions(): void
    {
        $labels = LeadFollowup::statusLabels();

        $this->assertSame('Ride Completed', $labels[LeadFollowup::STATUS_RIDE_COMPLETED]);
        $this->assertSame('Sales Follow-up', $labels[LeadFollowup::STATUS_SALES_FOLLOW_UP]);
        $this->assertSame('Close Follow-up', $labels[LeadFollowup::STATUS_CLOSE_FOLLOW_UP]);
    }

   
public function test_latest_payment_attempt_controls_rejected_dashboard_state(): void
{
    $salesperson = $this->createUser(
        UserType::SALES_EXECUTIVE,
        'Sales User'
    );

    $lead = $this->createLeadWithClient([
        'name' => 'Latest Payment Attempt Customer',
        'contact_number' => '+91-9437938769',
    ], [
        'representative_user_id' => $salesperson->id,
    ]);

    $followup = LeadFollowup::create([
        'id' => (string) Str::uuid(),
        'lead_id' => $lead->id,
        'followup_note' => 'Payment attempt',
        'followed_by' => $salesperson->id,
        'status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
    ]);

    $rejectedAt = now()->subMinutes(2)->startOfSecond();
    $approvedAt = now()->subMinute()->startOfSecond();

    $rejected = PaymentAuditTrail::create([
        'id' => (string) Str::uuid(),
        'lead_followup_id' => $followup->id,
        'paid_amount' => 1000,
        'payment_status' => PaymentAuditTrail::STATUS_REJECTED,
    ]);

    DB::table('payment_audit_trail')
        ->where('id', $rejected->id)
        ->update([
            'created_at' => $rejectedAt,
            'updated_at' => $rejectedAt,
        ]);

    $service = app(LeadStatusTransitionService::class);

    $this->assertTrue(
        $service->latestPaymentAttemptIsRejected($lead)
    );

    $approved = PaymentAuditTrail::create([
        'id' => (string) Str::uuid(),
        'lead_followup_id' => $followup->id,
        'paid_amount' => 1000,
        'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
    ]);

    DB::table('payment_audit_trail')
        ->where('id', $approved->id)
        ->update([
            'created_at' => $approvedAt,
            'updated_at' => $approvedAt,
        ]);

    $this->assertFalse(
        $service->latestPaymentAttemptIsRejected($lead)
    );
}


    public function test_manual_followup_rules_require_schedule_or_closing_note(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Manual Rule Customer',
            'contact_number' => '+91-9437938770',
        ], ['representative_user_id' => $salesperson->id]);
        // T-088: Sales Follow-up/Close Follow-up are Sales actions only after an
        // approved payment, so the schedule/remark rules are checked on a paid lead.
        $paidFollowup = LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Full payment received',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
        ]);
        PaymentAuditTrail::create([
            'id' => (string) Str::uuid(),
            'lead_followup_id' => $paidFollowup->id,
            'paid_amount' => 1000,
            'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
        ]);
        $service = app(LeadStatusTransitionService::class);

        try {
            $service->assertManualTransition($lead, $salesperson, LeadFollowup::STATUS_SALES_FOLLOW_UP, null, null);
            $this->fail('Sales Follow-up must require a schedule for a manual action.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('next_followup_date', $exception->errors());
        }

        try {
            $service->assertManualTransition($lead, $salesperson, LeadFollowup::STATUS_CLOSE_FOLLOW_UP, ' ', now());
            $this->fail('Close Follow-up must require a closing remark.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('notes', $exception->errors());
        }
    }

    public function test_paid_lead_opens_add_lead_form_with_same_client_preselected(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Paid Lead Customer',
            'contact_number' => '+91-9437938762',
            'alternate_number' => '+91-9437938762',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);

        $paidFollowup = LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Full payment received',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
            'created_at' => '2026-09-14 10:00:00',
            'updated_at' => '2026-09-14 10:00:00',
        ]);
        // Repeat booking requires an effective approved payment (partial or full).
        $this->approvePayment($paidFollowup);

        $this->actingAs($salesperson);

        $view = app(ClientController::class)->create(
            Request::create('/admin/lead/create', 'GET', [
                'repeat_from_lead' => $lead->id,
            ])
        );

        $data = $view->getData();

        $this->assertSame($lead->id, $data['repeatLead']->id);
        $this->assertSame($lead->client_id, $data['repeatClientId']);
        $this->assertSame($lead->client_id, $data['repeatClient']->id);
    }

    public function test_paid_status_without_approved_payment_does_not_open_repeat_form(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Unapproved Payment Customer',
            'contact_number' => '+91-9437938763',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);
        $followup = LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Full payment received',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
        ]);
        PaymentAuditTrail::create([
            'id' => (string) Str::uuid(),
            'lead_followup_id' => $followup->id,
            'paid_amount' => 1000,
            'payment_status' => PaymentAuditTrail::STATUS_REJECTED,
        ]);

        $this->actingAs($salesperson);

        $data = app(ClientController::class)->create(
            Request::create('/admin/lead/create', 'GET', ['repeat_from_lead' => $lead->id])
        )->getData();

        $this->assertFalse($lead->fresh()->canStartManualRepeatLead());
        $this->assertNull($data['repeatLead']);
        $this->assertNull($data['repeatClientId']);
    }

    public function test_paid_repeat_create_form_posts_repeat_source_with_selected_client(): void
    {
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $lead = $this->createLeadWithClient([
            'name' => 'Paid Lead Customer',
            'contact_number' => '+91-9437938762',
            'alternate_number' => '+91-9437938762',
        ], [
            'representative_user_id' => $salesperson->id,
        ]);

        $paidFollowup = LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Partial payment received',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
        ]);
        // Repeat booking requires an effective approved payment (partial or full).
        $this->approvePayment($paidFollowup);

        $this->actingAs($salesperson);
        view()->share('errors', new ViewErrorBag());

        $html = app(ClientController::class)
            ->create(Request::create('/admin/lead/create', 'GET', [
                'repeat_from_lead' => $lead->id,
            ]))
            ->render();

        $this->assertStringContainsString(
            'name="repeat_from_lead"',
            $html
        );
        $this->assertStringContainsString(
            'value="' . e($lead->id) . '"',
            $html
        );
        $this->assertStringContainsString(
            'id="client_id_field" value="' . e($lead->client_id) . '"',
            $html
        );
    }

    public function test_manual_repeat_booking_creates_new_lead_for_same_paid_client(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Sales User');
        $product = Product::create([
            'id' => (string) Str::uuid(),
            'product' => 'Helicopter Charter',
            'status' => 1,
        ]);
        $service = Service::create([
            'id' => (string) Str::uuid(),
            'service' => 'Helicopter Charter',
            'status' => 1,
        ]);
        $lead = $this->createLeadWithClient([
            'name' => 'Paid Lead Customer',
            'contact_number' => '+91-9437938762',
            'alternate_number' => '+91-9437938762',
        ], [
            'representative_user_id' => $salesperson->id,
            'product_ids' => [$product->id],
            'service_ids' => [$service->id],
        ]);

        $paidFollowup = LeadFollowup::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => now()->addDay(),
            'followup_note' => 'Full payment received',
            'followed_by' => $salesperson->id,
            'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
        ]);
        // Repeat booking requires an effective approved payment (partial or full).
        $this->approvePayment($paidFollowup);

        $this->actingAs($salesperson);

        $response = $this->post(route('admin.clients.store'), [
            'client_id' => $lead->client_id,
            'repeat_from_lead' => $lead->id,
            'name' => 'Paid Lead Customer',
            'contact_country_code' => '+91',
            'contact_number' => '9437938762',
            'alternate_number' => '9437938762',
            'whatsapp_country_code' => '+91',
            'product_ids' => [$product->id],
            'service_ids' => [$service->id],
            'number_of_passengers' => 1,
            'trips' => [[
                'from_date' => now()->addDays(2)->format('Y-m-d H:i'),
                'to_date' => now()->addDays(2)->addHour()->format('Y-m-d H:i'),
                'from_place' => 'Mumbai',
                'to_place' => 'Goa',
            ]],
            'next_follow_up' => now()->addDay()->format('Y-m-d H:i'),
            'representative_user_id' => $salesperson->id,
            'status' => LeadFollowup::STATUS_INITIATED,
        ]);

        $response->assertRedirect(route('admin.clients.create'));

        $this->assertSame(
            2,
            Lead::query()
                ->where('client_id', $lead->client_id)
                ->count()
        );
    }

    public function test_manual_assignment_creates_today_followup_when_lead_has_no_followup(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

        Carbon::setTestNow(Carbon::create(2026, 8, 31, 12, 0, 0));

        $superAdmin = $this->createUser(UserType::SUPER_ADMIN, 'Super Admin');
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Akshita Borakar');
        $product = Product::create([
            'id' => (string) Str::uuid(),
            'product' => 'Empty',
            'status' => 1,
        ]);

        $lead = $this->createLeadWithClient([
            'name' => 'Manual WhatsApp Customer',
            'contact_number' => '+91-9437938765',
        ], [
            'representative_user_id' => null,
            'product_ids' => [$product->id],
        ]);

        $response = $this
            ->actingAs($superAdmin)
            ->put(
                route('admin.leads.update', $lead),
                [
                    'name' => 'Manual WhatsApp Customer',
                    'email' => null,
                    'contact_country_code' => '+91',
                    'contact_number' => '9437938765',
                    'whatsapp_country_code' => '+91',
                    'alternate_number' => null,
                    'country_id' => null,
                    'address' => null,
                    'company_name' => null,
                    'gst_number' => null,
                    'city' => null,
                    'date_of_birth' => null,
                    'number_of_passengers' => 1,
                    'occasion' => null,
                    'trips' => [
                        [
                            'id' => '',
                            'from_date' => '2026-09-01 10:00',
                            'to_date' => '2026-09-01 11:00',
                            'from_place' => 'Indore',
                            'to_place' => 'Delhi',
                        ],
                    ],
                    'product_ids' => [$product->id],
                    'service_ids' => [],
                    'next_followup_date' => null,
                    'representative_user_id' => $salesperson->id,
                    'requirement_description' => 'Assigned manually from super admin.',
                ]
            );

            $response->assertSessionHasNoErrors();

            $response->assertRedirect(
                url('/admin/leads/' . $lead->id . '/follow-up/create')
            );

        $response->assertRedirect(
            url('/admin/leads/' . $lead->id . '/follow-up/create')
        );

        $lead->refresh();

        $this->assertSame(
            $salesperson->id,
            $lead->representative_user_id
        );
        $this->assertDatabaseHas(
            'lead_followups',
            [
                'lead_id' => $lead->id,
                'followed_by' => $salesperson->id,
                'status' => 1,
            ]
        );

        $followup = LeadFollowup::query()
            ->where('lead_id', $lead->id)
            ->firstOrFail();

        $this->assertNotNull($followup->next_followup_date);
        $this->assertSame(
            '2026-08-31 12:00:00',
            $followup->next_followup_date->format('Y-m-d H:i:s')
        );
    }

    public function test_assigned_lead_creation_without_followup_input_uses_current_time(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

        Carbon::setTestNow(Carbon::create(2026, 8, 31, 12, 0, 0));

        $superAdmin = $this->createUser(UserType::SUPER_ADMIN, 'Super Admin');
        $salesperson = $this->createUser(UserType::SALES_EXECUTIVE, 'Akshita Borakar');

        $product = Product::create([
            'id' => (string) Str::uuid(),
            'product' => 'Private Jet',
            'status' => 1,
        ]);

        $service = Service::create([
            'id' => (string) Str::uuid(),
            'service' => 'Charter',
            'status' => 1,
        ]);

        $response = $this
            ->actingAs($superAdmin)
            ->post(route('admin.clients.store'), [
                'name' => 'Assigned Creation Customer',
                'email' => null,
                'contact_country_code' => '+91',
                'contact_number' => '9437938766',
                'alternate_number' => null,
                'whatsapp_country_code' => '+91',
                'product_ids' => [$product->id],
                'service_ids' => [$service->id],
                'number_of_passengers' => 1,
                'trips' => [
                    [
                        'from_date' => '2026-09-01 10:00',
                        'to_date' => '2026-09-01 11:00',
                        'from_place' => 'Indore',
                        'to_place' => 'Delhi',
                    ],
                ],
                'representative_user_id' => $salesperson->id,
                'status' => LeadFollowup::STATUS_INITIATED,
            ]);

        $response->assertRedirect(route('admin.clients.create'));

        $lead = Lead::query()
            ->where('representative_user_id', $salesperson->id)
            ->latest('created_at')
            ->firstOrFail();

        $followup = LeadFollowup::query()
            ->where('lead_id', $lead->id)
            ->firstOrFail();

        $this->assertNotNull($followup->next_followup_date);
        $this->assertSame(
            '2026-08-31 12:00:00',
            $followup->next_followup_date->format('Y-m-d H:i:s')
        );
    }

    private function approvePayment(LeadFollowup $followup, float $amount = 1000): PaymentAuditTrail
    {
        return PaymentAuditTrail::create([
            'id' => (string) Str::uuid(),
            'lead_followup_id' => $followup->id,
            'paid_amount' => $amount,
            'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
        ]);
    }

    private function createUser(string $role, string $name): User
    {
        $type = UserType::query()->create([
            'id' => (string) Str::uuid(),
            'user_type' => $role,
            'status' => 1,
        ]);

        return User::forceCreate([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'email' => Str::uuid() . '@example.test',
            'password' => 'secret',
            'user_type_id' => $type->id,
            'status' => 1,
        ]);
    }

    private function createLeadWithClient(array $clientData, array $leadData = []): Lead
    {
        $client = Client::create(array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'Test Client',
            'contact_number' => '+91-9000000000',
            'status' => 1,
        ], $clientData));

        return Lead::create(array_merge([
            'id' => (string) Str::uuid(),
            'client_id' => $client->id,
            'representative_user_id' => null,
            'service_ids' => null,
            'product_ids' => null,
            'number_of_passengers' => 1,
            'description' => 'Manual lead',
        ], $leadData));
    }

    private function createSchema(): void
    {
        Schema::create('user_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('user_type');
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->uuid('user_type_id')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('status')->default(1);
            $table->string('isd_code')->nullable();
            $table->timestamps();
        });

        Schema::create('cities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('country_id')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('gst_number')->nullable();
            $table->string('email')->nullable();
            $table->string('contact_number')->nullable();
            $table->string('alternate_number')->nullable();
            $table->uuid('country_id')->nullable();
            $table->uuid('city_id')->nullable();
            $table->string('address')->nullable();
            $table->text('description')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->integer('status')->default(1);
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('client_id');
            $table->uuid('representative_user_id')->nullable();
            $table->json('service_ids')->nullable();
            $table->json('product_ids')->nullable();
            $table->integer('number_of_passengers')->nullable();
            $table->text('description')->nullable();
            $table->string('occasion')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_rides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->timestamp('from_date')->nullable();
            $table->timestamp('to_date')->nullable();
            $table->string('from_place')->nullable();
            $table->string('to_place')->nullable();
            $table->timestamps();
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
        });

        // The lead index reads the optional AI-score configuration for its
        // dynamic score controls. Keep this isolated schema aligned with it.
        Schema::create('lead_ai_scoring_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->boolean('auto_analyse')->default(true);
            $table->string('model')->nullable();
            $table->longText('prompt')->nullable();
            $table->unsignedSmallInteger('cold_max')->default(39);
            $table->unsignedSmallInteger('neutral_max')->default(69);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->uuid('ai_model_profile_id')->nullable();
            $table->uuid('ai_agent_id')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_ai_scores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id')->index();
            $table->uuid('followup_id')->nullable();
            $table->uuid('previous_score_id')->nullable();
            $table->string('status', 20)->default('completed');
            $table->string('temperature', 20)->nullable();
            $table->unsignedSmallInteger('score')->nullable();
            $table->timestamps();
        });

        Schema::create('salesperson_availability', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->unique();
            $table->boolean('is_available')->default(false);
            $table->boolean('is_opted_in')->default(false);
            $table->timestamps();
        });

        Schema::create('lead_followups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->timestamp('next_followup_date')->nullable();
            $table->text('followup_note')->nullable();
            $table->integer('status')->default(0);
            $table->uuid('followed_by')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_allocation_queue', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->uuid('assigned_to')->nullable();
            $table->string('status')->default('queued');
            $table->string('reason')->nullable();
            $table->integer('attempt_count')->default(0);
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique('lead_id');
            $table->index('status');
            $table->index('assigned_to');
            $table->index('queued_at');
        });

        Schema::create('services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('service');
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('product');
            $table->integer('status')->default(1);
            $table->json('user_ids')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_audit_trail', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->string('field_name');
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->uuid('changed_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('payment_audit_trail', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_followup_id')->nullable();
            $table->integer('payment_status')->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->timestamps();
        });

        
Schema::create('lead_allocation_settings', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->string('office_start_time')->default('10:30');
    $table->string('office_end_time')->default('19:20');
    $table->unsignedInteger('popup_interval_minutes')->default(120);
    $table->unsignedInteger('minimum_leads_before_popup')->default(1);
    $table->boolean('auto_allocation_enabled')->default(true);
    $table->string('allocation_method')->default('balanced');
    $table->uuid('email_charter_owner_user_id')->nullable();
    $table->text('email_charter_product_ids')->nullable();
    $table->timestamps();
});

    }
}
