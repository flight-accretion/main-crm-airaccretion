<?php

use App\Models\Product;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;
use App\Http\Controllers\RideController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\TargetController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\CustomerRefundTwoStepController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\FollowupFileController;
use function App\Helpers\getCitiesByState;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\UserTypeController;
use function App\Helpers\getStatesByCountry;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\AccountsHomeController;
use App\Http\Controllers\ExtraServiceController;
use App\Http\Controllers\PaymentReviewController;
use App\Http\Controllers\ExceptionalController;
use App\Http\Controllers\LeadTrackingController;
use App\Http\Controllers\ProductSyncController;
use App\Http\Controllers\VendorPaymentController;
use App\Http\Controllers\ServiceAddressController;
use App\Http\Controllers\UpcomingFollowUpController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\NotificationMasterController;
use App\Http\Controllers\SendMessageController;
use Carbon\Carbon;

use App\Http\Controllers\SalesExecutiveManagementController;
use App\Http\Controllers\IvrCallTypeController;
use App\Http\Controllers\IvrDtmfRuleController;
use App\Http\Controllers\IvrAgentController;
use App\Http\Controllers\WhatsAppInboxController;
use App\Http\Controllers\WhatsAppAiAgentSettingController;
use App\Http\Controllers\BulkLeadCancelController;
use App\Http\Controllers\LeadTransferController;
use App\Http\Controllers\LeadAllocationSettingController;
use App\Http\Controllers\VendorExtraServiceController;
use App\Http\Controllers\LeadAiScoreController;
use App\Http\Controllers\AiModelProfileController;
use App\Http\Controllers\BookingEmailTemplateController;
use App\Http\Controllers\LeadBookingConfirmationEmailController;
use App\Http\Controllers\AiAgentController;
use App\Http\Controllers\AiKnowledgeReviewController;
use App\Http\Controllers\KpiDashboardController;
use App\Http\Controllers\KpiOutreachController;
use App\Http\Controllers\KpiManagementController;
use App\Http\Controllers\KpiWorkDoneController;
use App\Http\Controllers\AttendanceImportController;
use App\Http\Controllers\AttendanceSettingsController;
use App\Http\Controllers\OperationsCallDashboardController;
use App\Http\Controllers\OperationsLeadAssignmentController;
use App\Http\Controllers\OperationsDashboardController;
use App\Http\Controllers\OperationsFollowupController;
use App\Http\Controllers\OperationsRescheduleController;
use App\Http\Controllers\OperationsVendorRefundController;
use App\Http\Controllers\OperationsVendorFollowupController;
use App\Http\Controllers\OperationsKpiDashboardController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\LeadChatController;
use App\Http\Controllers\LeadChatNotificationController;
use App\Http\Controllers\GoogleChatOAuthController;
use App\Http\Controllers\Hr\HrDashboardController;
use App\Http\Controllers\Hr\OperationsManualKpiController;


/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/
// Route::get('/', function () {
//     return view('welcome');
// });

// Route::get('/', function () {
//     return view('admin.auth.login');
// })->name('login');


Route::get('/', function () {
    if (auth()->check()) {
        $role = auth()->user()->userType?->user_type;

        if ($role === \App\Models\UserType::OWNER) {
            return redirect()->route('admin.owner.dashboard');
        }

        if ($role === \App\Models\UserType::HR) {
            return redirect('/admin/hr');
        }

        if (in_array($role, \App\Models\UserType::SALES_ROLES, true)) {
            return redirect('/sales-dashboard');
        }

        if (in_array($role, \App\Models\UserType::OPERATIONS_ROLES, true)
            || in_array($role, \App\Models\UserType::ADMIN_ROLES, true)) {
            return redirect('/admin/rides/upcoming-ride');
        }

        if (in_array($role, \App\Models\UserType::ACCOUNTS_ROLES, true)) {
            return redirect('/admin/rides/ride-status');
        }

        return redirect('/admin/rides/upcoming-ride');
    }

    return view('admin.auth.login');
})->name('login');


/*
|--------------------------------------------------------------------------
| GOOGLE LOGIN
|--------------------------------------------------------------------------
*/

Route::get(
    '/auth/google',
    [
        GoogleLoginController::class,
        'redirect',
    ]
)->name(
    'google.login'
);


Route::get(
    '/auth/google/callback',
    [
        GoogleLoginController::class,
        'callback',
    ]
)->name(
    'google.callback'
);

// HELPER FUNCTION ROUTES
// State/City routes (web-accessible)
Route::get('/states/{countryId}', function ($countryId) {
    try {
        return response()->json([
            'states' => getStatesByCountry($countryId)
        ]);
    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 400);
    }
});

Route::get('/cities/{stateId}', function ($stateId) {
    try {
        return response()->json(getCitiesByState($stateId));
    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 400);
    }
});

Route::post('/', [UserController::class, 'login'])->name('login.attempt');
Route::post('/forgot-password', [UserController::class, 'sendResetLink'])->name('password.email');
Route::get('/reset-password/{token}', [UserController::class, 'showResetForm'])->name('password.reset');
Route::post('/reset-password', [UserController::class, 'resetPassword'])->name('password.update');
Route::get('/forgot-password', [UserController::class, 'showForgotPasswordForm'])->name('password.request');

Route::middleware([
    'auth',
    'active.user',
])->group(function () {

    Route::post('/logout', [UserController::class, 'logout'])->name('logout');


    // Shared profile for ALL authenticated CRM roles.
    Route::get(
        '/my-profile',
        [\App\Http\Controllers\AccountProfileController::class, 'show']
    )->name('account.profile');

    Route::put(
        '/my-profile',
        [\App\Http\Controllers\AccountProfileController::class, 'update']
    )->name('account.profile.update');

    /*
    |--------------------------------------------------------------------------
    | OWNER DASHBOARD
    |--------------------------------------------------------------------------
    */
    Route::get('/owner/dashboard', [\App\Http\Controllers\OwnerDashboardController::class, 'index'])
        ->middleware('role:OWNER')
        ->name('admin.owner.dashboard');

        Route::get(
            '/owner/sales-by-product',
            [
                \App\Http\Controllers\OwnerDashboardController::class,
                'productDetails'
            ]
        )
    ->middleware('role:OWNER')
    ->name('admin.owner.sales-by-product');


    Route::get(
    '/owner/sales-by-product/data',
    [
        \App\Http\Controllers\OwnerDashboardController::class,
        'productData'
    ]
)
    ->middleware('role:OWNER')
    ->name('admin.owner.sales-by-product.data');

    // T-057: Owner Dashboard attendance popup data (read-only JSON).
    Route::get('/owner/attendance/data', [\App\Http\Controllers\OwnerDashboardController::class, 'attendanceData'])
        ->middleware('role:OWNER')
        ->name('admin.owner.attendance.data');

    /*
    |--------------------------------------------------------------------------
    | AUTOMATION & QUEUE HEALTH (provisional access: Super Admin + Owner)
    |--------------------------------------------------------------------------
    */
    Route::prefix('/admin/automation-health')
        ->middleware('role:SUPER_ADMIN')
        ->name('admin.automation-health.')
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\AutomationHealthController::class, 'index'])->name('index');
            Route::get('/workers', [\App\Http\Controllers\AutomationHealthController::class, 'workers'])->name('workers');
            Route::get('/incidents/{incident}', [\App\Http\Controllers\AutomationHealthController::class, 'incident'])
                ->whereNumber('incident')->name('incidents.show');
            Route::post('/incidents/{incident}/resolve', [\App\Http\Controllers\AutomationHealthController::class, 'resolve'])
                ->whereNumber('incident')->name('incidents.resolve');
            Route::get('/executions/{execution}', [\App\Http\Controllers\AutomationHealthController::class, 'execution'])
                ->whereNumber('execution')->name('executions.show');
            Route::get('/runs/{run}', [\App\Http\Controllers\AutomationHealthController::class, 'run'])
                ->whereNumber('run')->name('runs.show');
            Route::post('/circuits/{circuit}/probe', [\App\Http\Controllers\AutomationHealthController::class, 'probe'])
                ->whereNumber('circuit')->name('circuits.probe');
        });

    Route::get('/admin/hr', [HrDashboardController::class, 'index'])
        ->middleware('role:HR,SUPER_ADMIN,OWNER')
        ->name('admin.hr.dashboard');
    Route::prefix('/admin/hr/operations-manual-kpi')
        ->middleware('role:HR,SUPER_ADMIN,OPERATIONS_ROLES')
        ->group(function () {
            Route::get('/', [OperationsManualKpiController::class, 'index'])
                ->middleware('role:HR,SUPER_ADMIN,OPERATIONS_ROLES,OWNER')
                ->name('admin.hr.operations-manual-kpi.index');
            Route::post('/', [OperationsManualKpiController::class, 'store'])
                ->name('admin.hr.operations-manual-kpi.store');
            Route::post('/{submission}/approve', [OperationsManualKpiController::class, 'approve'])
                ->middleware('role:HR,SUPER_ADMIN')
                ->name('admin.hr.operations-manual-kpi.approve');
            Route::post('/{submission}/reject', [OperationsManualKpiController::class, 'reject'])
                ->middleware('role:HR,SUPER_ADMIN')
                ->name('admin.hr.operations-manual-kpi.reject');
        });

    Route::get('/download-log', [UserController::class, 'downloadLog'])
        ->middleware('role:ADMIN_ROLES')
        ->name('log.download');
    Route::get('/storage/followups/{filename}', [FollowupFileController::class, 'show'])
        ->where('filename', '[^/]+')
        ->name('admin.followups.storage-fallback');


        Route::get(
    '/admin/google-chat/oauth',
    [
        GoogleChatOAuthController::class,
        'redirect'
    ]
)
    ->middleware('role:SUPER_ADMIN')
    ->name(
        'admin.google-chat.oauth'
    );


Route::get(
    '/admin/google-chat/oauth/callback',
    [
        GoogleChatOAuthController::class,
        'callback'
    ]
)
    ->middleware('role:SUPER_ADMIN')
    ->name(
        'admin.google-chat.oauth.callback'
    );

        /*
|--------------------------------------------------------------------------
| LEAD-WISE SALES â†” OPERATIONS CHAT
|--------------------------------------------------------------------------
*/


Route::get('admin/lead-chat', [\App\Http\Controllers\LeadChatOverviewController::class, 'index'])
    ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,OWNER')
    ->name('admin.lead-chat.overview');

Route::prefix('admin/lead-chat')
    ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,OWNER')
    ->name('admin.lead-chat.')
    ->group(function () {
        Route::get('/lead/{lead}/google/options', [\App\Http\Controllers\LeadGoogleChatConnectionController::class, 'options'])
            ->whereUuid('lead')->name('google.options');
        Route::post('/lead/{lead}/google/connect', [\App\Http\Controllers\LeadGoogleChatConnectionController::class, 'connect'])
            ->whereUuid('lead')->middleware('throttle:30,1')->name('google.connect');
        Route::post('/lead/{lead}/google/retry/{message}', [\App\Http\Controllers\LeadGoogleChatConnectionController::class, 'retry'])
            ->whereUuid('lead')->whereUuid('message')->middleware('throttle:30,1')->name('google.retry');

        Route::get(
            '/lead/{lead}',
            [
                LeadChatController::class,
                'index'
            ]
        )
            ->whereUuid('lead')
            ->name('index');


        Route::post(
            '/lead/{lead}/messages',
            [
                LeadChatController::class,
                'store'
            ]
        )
            ->whereUuid('lead')
            ->name('store');


        Route::patch(
            '/messages/{message}',
            [
                LeadChatController::class,
                'update'
            ]
        )
            ->whereUuid('message')
            ->name('update');


        Route::delete(
            '/messages/{message}',
            [
                LeadChatController::class,
                'destroy'
            ]
        )
            ->whereUuid('message')
            ->name('destroy');


        Route::post(
            '/messages/{message}/pin',
            [
                LeadChatController::class,
                'togglePin'
            ]
        )
            ->whereUuid('message')
            ->name('pin');


        Route::post(
            '/messages/{message}/react',
            [
                LeadChatController::class,
                'react'
            ]
        )
            ->whereUuid('message')
            ->name('react');


        Route::post(
            '/lead/{lead}/tasks',
            [
                LeadChatController::class,
                'createTask'
            ]
        )
            ->whereUuid('lead')
            ->name('task.store');


        Route::post(
            '/tasks/{task}/complete',
            [
                LeadChatController::class,
                'completeTask'
            ]
        )
            ->whereUuid('task')
            ->name('task.complete');


        Route::post(
            '/tasks/{task}/reopen',
            [
                LeadChatController::class,
                'reopenTask'
            ]
        )
            ->whereUuid('task')
            ->name('task.reopen');


        Route::get(
            '/attachments/{attachment}',
            [
                LeadChatController::class,
                'attachment'
            ]
        )
            ->whereUuid('attachment')
            ->name('attachment');
    });


/*
|--------------------------------------------------------------------------
| HEADER CHAT NOTIFICATIONS
|--------------------------------------------------------------------------
*/

Route::prefix('admin/chat-notifications')
    ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,OWNER')
    ->name('admin.chat-notifications.')
    ->group(function () {

        Route::get(
            '/',
            [
                LeadChatNotificationController::class,
                'index'
            ]
        )
            ->name('index');


        Route::get(
            '/{notification}/open',
            [
                LeadChatNotificationController::class,
                'open'
            ]
        )
            ->whereUuid('notification')
            ->name('open');


        Route::post(
            '/{notification}/read',
            [
                LeadChatNotificationController::class,
                'markRead'
            ]
        )
            ->whereUuid('notification')
            ->name('read');


        Route::post(
            '/mark-all-read',
            [
                LeadChatNotificationController::class,
                'markAllRead'
            ]
        )
            ->name('mark-all-read');


        Route::post(
            '/{notification}/clear',
            [
                LeadChatNotificationController::class,
                'clear'
            ]
        )
            ->whereUuid('notification')
            ->name('clear');


        Route::post(
            '/clear-all',
            [
                LeadChatNotificationController::class,
                'clearAll'
            ]
        )
            ->name('clear-all');
    });

    // Sales Dashboard
    Route::get('/sales-dashboard', [DashboardController::class, 'getSalesDashboard'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OWNER')->name('admin.sales-dashboard');
    Route::get('/sales-dashboard/target-progress', [DashboardController::class, 'getTargetProgressData'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OWNER')->name('admin.sales-dashboard.target-progress');
    Route::get('/sales-dashboard/overview-data', [DashboardController::class, 'getSalesDashboardOverviewData'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OWNER')->name('admin.sales-dashboard.overview-data');
    Route::get('/sales-dashboard/product-summary', [DashboardController::class, 'getProductSummaryData'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OWNER')->name('admin.sales-dashboard.product-summary');
    Route::get('/sales-dashboard/today-followups', [DashboardController::class, 'getTodayFollowUpsData'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OWNER')->name('admin.sales-dashboard.today-followups');
    Route::post('/sales-dashboard/popup/accept', [DashboardController::class, 'acceptPopup'])->middleware('role:ADMIN_ROLES,SALES_ROLES')->name('admin.sales-dashboard.popup.accept');
    Route::post('/sales-dashboard/popup/decline', [DashboardController::class, 'declinePopup'])->middleware('role:ADMIN_ROLES,SALES_ROLES')->name('admin.sales-dashboard.popup.decline');
    Route::post('/sales-dashboard/daily-update', [DashboardController::class, 'storeDailyUpdate'])->middleware('role:ADMIN_ROLES,SALES_ROLES')->name('admin.sales-dashboard.daily-update.store');

    Route::get('/admin/kpi', [KpiDashboardController::class, 'index'])
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,HR,OWNER')
        ->name('admin.kpi.index');

    Route::get('/admin/kpi/details/{metric}', [KpiDashboardController::class, 'details'])
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,HR,OWNER')
        ->name('admin.kpi.details');


    Route::prefix('admin/attendance')->group(function () {
        Route::post('/calendar/weekoffs', [\App\Http\Controllers\AttendanceCalendarController::class, 'weekoffs'])
            ->middleware('role:HR,SUPER_ADMIN')->name('admin.attendance.calendar.weekoffs');
        Route::post('/calendar/holidays', [\App\Http\Controllers\AttendanceCalendarController::class, 'holidays'])
            ->middleware('role:HR,SUPER_ADMIN')->name('admin.attendance.calendar.holidays');
        Route::post('/calendar/swaps', [\App\Http\Controllers\AttendanceCalendarController::class, 'swaps'])
            ->middleware('role:HR,SUPER_ADMIN')->name('admin.attendance.calendar.swaps');
        Route::delete('/calendar/swaps/{swap}', [\App\Http\Controllers\AttendanceCalendarController::class, 'destroySwap'])
            ->middleware('role:HR,SUPER_ADMIN')->name('admin.attendance.calendar.swaps.destroy');
        Route::get('/import', [AttendanceImportController::class, 'index'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES,OWNER')
            ->name('admin.attendance.import.index');

        Route::get('/import/sample', [AttendanceImportController::class, 'downloadSample'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES,OWNER')
            ->name('admin.attendance.import.sample');

        Route::get('/corrections', [\App\Http\Controllers\AttendanceCorrectionController::class, 'index'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES')->name('admin.attendance.corrections.index');
        Route::post('/corrections/records/{record}', [\App\Http\Controllers\AttendanceCorrectionController::class, 'store'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES')->name('admin.attendance.corrections.store');
        Route::post('/corrections/{correction}/decision', [\App\Http\Controllers\AttendanceCorrectionController::class, 'decide'])
            ->middleware('role:SUPER_ADMIN')->name('admin.attendance.corrections.decide');
        Route::post('/corrections/{correction}/reverse', [\App\Http\Controllers\AttendanceCorrectionController::class, 'reverse'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES')->name('admin.attendance.corrections.reverse');
        Route::post('/payroll-periods/close', [\App\Http\Controllers\AttendanceCorrectionController::class, 'close'])
            ->middleware('role:SUPER_ADMIN')->name('admin.attendance.periods.close');
        Route::post('/import/preview', [AttendanceImportController::class, 'preview'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES')
            ->name('admin.attendance.import.preview');

        Route::post('/import/confirm', [AttendanceImportController::class, 'confirm'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES')
            ->name('admin.attendance.import.confirm');

        Route::get('/import/{import}', [AttendanceImportController::class, 'show'])
            ->middleware('role:ATTENDANCE_IMPORT_ROLES,OWNER')->name('admin.attendance.import.show');

        Route::get('/settings', [AttendanceSettingsController::class, 'index'])
            ->middleware('role:ADMIN_ROLES,HR')
            ->name('admin.attendance.settings.index');

        Route::post('/settings/policies', [AttendanceSettingsController::class, 'storePolicy'])
            ->middleware('role:ADMIN_ROLES,HR')
            ->name('admin.attendance.settings.policies.store');

        Route::put('/settings/policies/{policy}', [AttendanceSettingsController::class, 'updatePolicy'])
            ->middleware('role:ADMIN_ROLES,HR')
            ->name('admin.attendance.settings.policies.update');

        Route::post('/settings/assignments', [AttendanceSettingsController::class, 'storeAssignments'])
            ->middleware('role:ADMIN_ROLES,HR')
            ->name('admin.attendance.settings.assignments.store');
    });

/*
|--------------------------------------------------------------------------
| KPI Daily Outreach
|--------------------------------------------------------------------------
|
| GET page:
| Admin/Super Admin + Sales + Accounts
|
| Actions:
| Preserve existing Sales/Admin action permissions.
|
*/

Route::get(
    '/admin/kpi/outreach',
    [
        KpiOutreachController::class,
        'index'
    ]
)
    ->middleware(
        'role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,HR,OWNER'
    )
    ->name(
        'admin.kpi.outreach.index'
    );


    Route::prefix(
        'admin/kpi/outreach'
    )
        ->middleware(
            'role:SALES_ROLES,ADMIN_ROLES'
        )
        ->group(function () {

        
    Route::post(
        '/{assignment}/save',
        [
            KpiOutreachController::class,
            'save'
        ]
    )
        ->whereUuid('assignment')
        ->name('admin.kpi.outreach.save');


        Route::post(
            '/{assignment}/dnp',
            [
                KpiOutreachController::class,
                'dnp'
            ]
        )
            ->whereUuid('assignment')
            ->name(
                'admin.kpi.outreach.dnp'
            );


        Route::post(
            '/{assignment}/remark',
            [
                KpiOutreachController::class,
                'remark'
            ]
        )
            ->whereUuid('assignment')
            ->name(
                'admin.kpi.outreach.remark'
            );


        Route::post(
            '/get-more',
            [
                KpiOutreachController::class,
                'extra'
            ]
        )
            ->name(
                'admin.kpi.outreach.extra'
            );


        Route::get(
            '/{assignment}/create-lead',
            [
                KpiOutreachController::class,
                'createLead'
            ]
        )
            ->whereUuid('assignment')
            ->name(
                'admin.kpi.outreach.create-lead'
            );
    });

    Route::prefix('admin/kpi/work-done')
        ->middleware('role:SALES_ROLES,ADMIN_ROLES,HR,OWNER')
        ->group(function () {
            Route::get('/', [KpiWorkDoneController::class, 'index'])
                ->name('admin.kpi.work-done.index');
            Route::get('/details', [KpiWorkDoneController::class, 'details'])
                ->name('admin.kpi.work-done.details');
        });

    Route::get('admin/kpi-history', [\App\Http\Controllers\HistoricPerformanceController::class, 'index'])
        ->middleware('role:SUPER_ADMIN,HR,OWNER')->name('admin.kpi.history.index');
    Route::get('admin/kpi-history/download', [\App\Http\Controllers\HistoricPerformanceController::class, 'download'])
        ->middleware('role:SUPER_ADMIN,HR,OWNER')->name('admin.kpi.history.download');

    Route::get('admin/kpi-management', [KpiManagementController::class, 'index'])
        ->middleware('role:SUPER_ADMIN,HR')
        ->name('admin.kpi.manage');

    Route::prefix('admin/kpi-management')
        ->middleware('role:SUPER_ADMIN,HR')
        ->group(function () {
            Route::post('/templates', [KpiManagementController::class, 'storeTemplate'])
                ->name('admin.kpi.templates.store');
            Route::put('/templates/{template}', [KpiManagementController::class, 'updateTemplate'])
                ->whereUuid('template')
                ->name('admin.kpi.templates.update');
            Route::post('/metrics', [KpiManagementController::class, 'storeMetric'])
                ->name('admin.kpi.metrics.store');
            Route::put('/metrics/{metric}', [KpiManagementController::class, 'updateMetric'])
                ->whereUuid('metric')
                ->name('admin.kpi.metrics.update');
            Route::post('/assignments', [KpiManagementController::class, 'assignUser'])
                ->name('admin.kpi.assignments.store');
            Route::post('/working-days', [KpiManagementController::class, 'saveWorkingDay'])
                ->name('admin.kpi.working-days.store');
            Route::post('/user-non-working-days', [KpiManagementController::class, 'saveUserNonWorkingDay'])
                ->name('admin.kpi.user-non-working-days.store');
            Route::post('/manual-values', [KpiManagementController::class, 'saveManualValue'])
                ->name('admin.kpi.manual-values.store');
            Route::post('/automation/sync', [KpiManagementController::class, 'syncDefaultTemplate'])
                ->name('admin.kpi.automation.sync');
            Route::post('/team-memberships', [KpiManagementController::class, 'saveTeamMembership'])
                ->name('admin.kpi.team-memberships.store');
            Route::delete('/team-memberships/{membership}', [KpiManagementController::class, 'deleteTeamMembership'])
                ->whereUuid('membership')
                ->name('admin.kpi.team-memberships.delete');
        });

    // WhatsApp AI knowledge review (Drive/n8n knowledge, Meta Catalog mapping).
    Route::prefix('admin/ai-knowledge')
        ->middleware('role:ADMIN_ROLES,OWNER_ROLES')
        ->name('admin.ai-knowledge.')
        ->group(function () {
            Route::get('/', [AiKnowledgeReviewController::class, 'index'])->name('index');
            Route::get('/pages', [AiKnowledgeReviewController::class, 'pages'])->name('pages');
            Route::post('/pages', [AiKnowledgeReviewController::class, 'decidePage'])->name('pages.decide');
            Route::get('/items/{item}', [AiKnowledgeReviewController::class, 'show'])
                ->whereUuid('item')
                ->name('show');
            Route::post('/items/{item}/decision', [AiKnowledgeReviewController::class, 'decide'])
                ->whereUuid('item')
                ->name('decide');
        });

    Route::prefix('admin/whatsapp')
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,OWNER')
        ->name('admin.whatsapp.')
        ->group(function () {

        Route::post(
    '/ai-agents',
    [
        AiAgentController::class,
        'store'
            ]
        )->middleware('role:ADMIN_ROLES')
        ->name(
            'ai-agents.store'
        );


        Route::put(
            '/ai-agents/{aiAgent}',
            [
                AiAgentController::class,
                'update'
            ]
        )->middleware('role:ADMIN_ROLES')
        ->name(
            'ai-agents.update'
        );


        Route::delete(
            '/ai-agents/{aiAgent}',
            [
                AiAgentController::class,
                'destroy'
            ]
        )->middleware('role:ADMIN_ROLES')
        ->name(
            'ai-agents.destroy'
        );

            Route::get('/', [WhatsAppInboxController::class, 'index'])
                ->name('index');
            Route::get('/ai-agent', [WhatsAppAiAgentSettingController::class, 'edit'])
                ->middleware('role:ADMIN_ROLES')
                ->name('ai-agent.edit');
            Route::put('/ai-agent', [WhatsAppAiAgentSettingController::class, 'update'])
                ->middleware('role:ADMIN_ROLES')
                ->name('ai-agent.update');
                Route::post(
                '/ai-agent/test-connection',
                [
                    WhatsAppAiAgentSettingController::class,
                    'testConnection'
                ]
            )->middleware('role:ADMIN_ROLES')
            ->name(
                'ai-agent.test-connection'
            );

            Route::post(
    '/ai-models',
    [
        AiModelProfileController::class,
        'store'
            ]
        )->middleware('role:ADMIN_ROLES')
        ->name(
            'ai-models.store'
        );

        Route::put(
            '/ai-models/{aiModelProfile}',
            [
                AiModelProfileController::class,
                'update'
            ]
        )->middleware('role:ADMIN_ROLES')
        ->name(
            'ai-models.update'
        );

        Route::delete(
            '/ai-models/{aiModelProfile}',
            [
                AiModelProfileController::class,
                'destroy'
            ]
        )->middleware('role:ADMIN_ROLES')
        ->name(
            'ai-models.destroy'
        );

        Route::post(
            '/ai-models/test-connection',
            [
                AiModelProfileController::class,
                'testConnection'
            ]
        )->middleware('role:ADMIN_ROLES')
        ->name(
            'ai-models.test-connection'
        );

            Route::get('/conversations', [WhatsAppInboxController::class, 'conversations'])
                ->name('conversations');
            Route::get('/conversations/{conversation}/messages', [WhatsAppInboxController::class, 'messages'])
                ->name('messages');
            Route::get('/media/{message}', [WhatsAppInboxController::class, 'media'])
                ->name('media.show');
            Route::post('/conversations/{conversation}/send', [WhatsAppInboxController::class, 'send'])
                ->name('send');
            Route::post('/conversations/{conversation}/read', [WhatsAppInboxController::class, 'read'])
                ->name('read');
        });

        Route::prefix('admin/operations-whatsapp')
        ->middleware(
            'role:OPERATIONS_ROLES,ADMIN_ROLES,OWNER'
        )
        ->name('admin.operations-whatsapp.')
        ->group(function () {

            Route::get(
                '/',
                [WhatsAppInboxController::class, 'index']
            )->name('index');

            Route::get(
                '/conversations',
                [WhatsAppInboxController::class, 'conversations']
            )->name('conversations');

            Route::get(
                '/conversations/{conversation}/messages',
                [WhatsAppInboxController::class, 'messages']
            )->name('messages');

            Route::post(
                '/conversations/{conversation}/send',
                [WhatsAppInboxController::class, 'send']
            )->name('send');

            Route::post(
                '/conversations/{conversation}/read',
                [WhatsAppInboxController::class, 'read']
            )->name('read');

            Route::get(
                '/media/{message}',
                [WhatsAppInboxController::class, 'media']
            )->name('media.show');
        });


    Route::post('/admin/vendor-extra-services', [VendorExtraServiceController::class, 'store'])
        ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
        ->name('admin.vendor-extra-services.store');

    /* MSG91 campaign routes are intentionally separate from the CRM inbox and
       existing WhatsCRM/booking routes. Controllers perform sender and scope checks. */
    Route::prefix('admin/msg91-whatsapp')->name('admin.msg91.')->group(function () {
        Route::get('/campaigns', [\App\Http\Controllers\Msg91CampaignController::class, 'index'])->name('campaigns.index');
        Route::get('/campaigns/{campaign}', [\App\Http\Controllers\Msg91CampaignController::class, 'show'])->whereUuid('campaign')->name('campaigns.show');
        Route::post('/campaigns/preview', [\App\Http\Controllers\Msg91CampaignController::class, 'preview'])->middleware('throttle:30,1')->name('campaigns.preview');
        Route::post('/campaigns', [\App\Http\Controllers\Msg91CampaignController::class, 'store'])->middleware('throttle:10,1')->name('campaigns.store');
        Route::post('/campaigns/{campaign}/cancel', [\App\Http\Controllers\Msg91CampaignController::class, 'cancel'])->whereUuid('campaign')->name('campaigns.cancel');
        
        Route::post(
            '/campaigns/{campaign}/retry-failed',
            [\App\Http\Controllers\Msg91CampaignController::class, 'retryFailed']
        )
            ->whereUuid('campaign')
            ->middleware('throttle:5,1')
            ->name('campaigns.retry-failed');
        Route::get('/admin/subscriptions', [\App\Http\Controllers\Msg91WhatsAppAdminController::class, 'index'])->middleware('role:ADMIN_ROLES')->name('admin.index');
        Route::put('/admin/subscriptions', [\App\Http\Controllers\Msg91WhatsAppAdminController::class, 'save'])->middleware('role:ADMIN_ROLES')->name('admin.save');
        Route::get('/templates', [\App\Http\Controllers\Msg91WhatsAppTemplateController::class, 'index'])->middleware('role:ADMIN_ROLES,SALES_ROLES')->name('templates.index');
        Route::post('/templates', [\App\Http\Controllers\Msg91WhatsAppTemplateController::class, 'save'])->middleware('role:SUPER_ADMIN')->name('templates.save');
        Route::post('/templates/create', [\App\Http\Controllers\Msg91WhatsAppTemplateController::class, 'create'])->middleware('role:ADMIN_ROLES,SALES_ROLES')->name('templates.create');
        Route::delete(
            '/templates/{template}',
            [\App\Http\Controllers\Msg91WhatsAppTemplateController::class, 'destroy']
        )->whereUuid('template')->middleware('role:SUPER_ADMIN')->name('templates.destroy');
        Route::post('/templates/senders/{sender}/sync', [\App\Http\Controllers\Msg91WhatsAppTemplateController::class, 'sync'])->whereUuid('sender')->middleware('role:ADMIN_ROLES,SALES_ROLES')->name('templates.sync');
        Route::post('/admin/subscriptions/refresh-senders',
        [\App\Http\Controllers\Msg91WhatsAppAdminController::class, 'refreshSenders'])
        ->middleware(['role:ADMIN_ROLES', 'throttle:3,1'])
        ->name('admin.refresh-senders');
    });


    Route::delete('/admin/vendor-extra-services/{id}', [VendorExtraServiceController::class, 'destroy'])
        ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
        ->name('admin.vendor-extra-services.destroy');

    Route::get('/admin/lead-allocation/settings', [LeadAllocationSettingController::class, 'edit'])
        ->middleware('role:ADMIN_ROLES')
        ->name('admin.lead-allocation.settings.edit');

    Route::put('/admin/lead-allocation/settings', [LeadAllocationSettingController::class, 'update'])
        ->middleware('role:ADMIN_ROLES')
        ->name('admin.lead-allocation.settings.update');

    Route::get(
        '/admin/booking-email-template',
        [BookingEmailTemplateController::class, 'edit']
    )
        ->middleware('role:ADMIN_ROLES')
        ->name('admin.booking-email-template.edit');

    Route::put(
        '/admin/booking-email-template',
        [BookingEmailTemplateController::class, 'update']
    )
        ->middleware('role:ADMIN_ROLES')
        ->name('admin.booking-email-template.update');

    Route::post('/admin/booking-email-template/test', [BookingEmailTemplateController::class, 'sendTest'])
        ->middleware(['role:ADMIN_ROLES', 'throttle:5,1'])->name('admin.booking-email-template.test');
    Route::post('/admin/booking-email-template/restore/{revision}', [BookingEmailTemplateController::class, 'restore'])
        ->middleware('role:ADMIN_ROLES')->name('admin.booking-email-template.restore');



        Route::prefix('admin/operations/vendor-refunds')
    ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')
    ->name('admin.operations.vendor-refunds.')
    ->group(function () {

        // Vendor Refund pending list
        Route::get(
            '/',
            [
                OperationsVendorRefundController::class,
                'index'
            ]
        )->name('index');

        // Right-side details drawer
        Route::get(
            '/{vendorPayment}/details',
            [
                OperationsVendorRefundController::class,
                'show'
            ]
        )->name('show');

        // Save refund information / proof / remarks
        Route::post(
            '/{vendorPayment}/update',
            [
                OperationsVendorRefundController::class,
                'update'
            ]
        )->name('update');

        // Download uploaded vendor refund proof (single VendorRefund row)
        Route::get(
            '/proof/{vendorRefund}',
            [
                OperationsVendorRefundController::class,
                'downloadProof'
            ]
        )->name('proof.download');

        // Download Vendor Refund PDF (same layout as preview)
        Route::get(
            '/{vendorPayment}/download',
            [
                OperationsVendorRefundController::class,
                'download'
            ]
        )->name('download');

        // Preview Vendor Refund (same Blade as download)
        Route::get(
            '/{vendorPayment}/preview',
            [
                OperationsVendorRefundController::class,
                'preview'
            ]
        )->name('preview');

        // Mark Vendor Refund completed
        Route::post(
            '/{vendorPayment}/mark-done',
            [
                OperationsVendorRefundController::class,
                'markDone'
            ]
        )->name('mark-done');
    });

    Route::prefix('admin/lead')->group(function () {
        Route::get('/', [ClientController::class, 'index'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,HR,OWNER')->name('admin.clients.index');
        Route::get('/create', [ClientController::class, 'create'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.create');

        Route::post('/', [ClientController::class, 'store'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.store');
        Route::get('/{client}/edit', [ClientController::class, 'edit'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.edit');
        Route::get('/search-clients', [ClientController::class, 'searchClients'])
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
        ->name('admin.clients.search');
        Route::put('/{client}', [ClientController::class, 'update'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.update');
        Route::get('/{client}', [ClientController::class, 'view'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,HR,OWNER')->name('admin.clients.view');
        Route::delete('/{client}', [ClientController::class, 'destroy'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.destroy');
        Route::patch('/toggle-status/{client}', [ClientController::class, 'toggleStatus'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.toggle-status');
        Route::get('/{client}/follow-up/create', [ClientController::class, 'createFollowUp'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.follow-up.create');
        Route::post('/{client}/follow-up', [ClientController::class, 'storeFollowUp'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.follow-up.store');
        Route::post('/{client}/generate-passenger-registration-link', [ClientController::class, 'generatePassengerRegistrationLink'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')->name('admin.clients.generate-passenger-registration-link');
        Route::get('/{client}/get-passenger-registration-link', [ClientController::class, 'getPassengerRegistrationLink'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,HR,OWNER')->name('admin.clients.get-passenger-registration-link');
        // Route::post('/get-extra-services-by-services', [ClientController::class, 'getExtraServicesByServices']);
    });
    Route::get('/fetch-services/{productId}', [ClientController::class, 'fetchServices'])
        ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,OWNER')
        ->name('admin.clients.fetch-services');

    // Lead Tracking Routes
    Route::prefix('admin/lead-tracking')->group(function () {
        Route::get('/', [LeadTrackingController::class, 'index'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OWNER')
            ->name('admin.lead-tracking.index');
        Route::get('/{id}', [LeadTrackingController::class, 'show'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OWNER')
            ->name('admin.lead-tracking.show');
    });

    // Accounts may inspect Ride Status bookings; the controller enforces booking eligibility.
    Route::get('/admin/leads/{lead}', [ClientController::class, 'viewLead'])
        ->whereUuid('lead')
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')
        ->name('admin.leads.view');

    // Separate route group for lead-specific operations
    Route::prefix('admin/leads')
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,OWNER')
        ->group(function () {

 /*
    |--------------------------------------------------------------------------
    | Lead Transfer Routes
    |--------------------------------------------------------------------------
    */
Route::post(
    '/transfers/direct-assign',
    [
        LeadTransferController::class,
        'directAssign'
    ]
)
    ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
    ->name(
        'admin.leads.transfer.direct-assign'
    );

    Route::get(
        '/transfers/pending-count',
        [LeadTransferController::class, 'pendingCount']
    )
        ->name('admin.leads.transfers.pending-count');

    // Transfer request inbox
    Route::get(
        '/transfers',
        [LeadTransferController::class, 'index']
    )
        ->name('admin.leads.transfers.index');

    // Bulk lead request from Sales Report
    Route::post('/{lead}/claim', [LeadTransferController::class, 'claim'])
        ->middleware('role:SALES_ROLES')
        ->name('admin.leads.transfer.claim');

    // Bulk lead request from Sales Report
    Route::post(
        '/transfers/bulk-request',
        [LeadTransferController::class, 'bulkStore']
    )
        ->name('admin.leads.transfer.bulk');

    Route::post(
        '/bulk-cancel',
        BulkLeadCancelController::class
    )
        ->middleware('role:ADMIN_ROLES')
        ->name('admin.leads.bulk-cancel');

    // Bulk own-lead transfer offer from Report
    Route::post(
        '/transfers/bulk-offer',
        [LeadTransferController::class, 'bulkOffer']
    )
        ->name('admin.leads.transfer.offer-bulk');

    // Request one lead for logged-in user
    Route::post(
        '/{lead}/transfer',
        [LeadTransferController::class, 'store']
    )
        ->whereUuid('lead')
        ->name('admin.leads.transfer.store');

    // Approve transfer
    Route::post(
        '/transfers/{transfer}/accept',
        [LeadTransferController::class, 'accept']
    )
        ->whereUuid('transfer')
        ->name('admin.leads.transfer.accept');

    // Reject transfer
    Route::post(
        '/transfers/{transfer}/reject',
        [LeadTransferController::class, 'reject']
    )
        ->whereUuid('transfer')
        ->name('admin.leads.transfer.reject');


    //     Route::post(
    // '/{lead}/transfer',
    //         [LeadTransferController::class, 'store']
    //     )
    //         ->whereUuid('lead')
    //         ->name('admin.leads.transfer.store');

    //     Route::post(
    //         '/transfers/{transfer}/accept',
    //         [LeadTransferController::class, 'accept']
    //     )
    //         ->whereUuid('transfer')
    //         ->name('admin.leads.transfer.accept');

    //     Route::post(
    //         '/transfers/{transfer}/reject',
    //         [LeadTransferController::class, 'reject']
    //     )
    //         ->whereUuid('transfer')
    //         ->name('admin.leads.transfer.reject');
        // Static routes first so segments like "import" are not captured by the dynamic {lead} binding
        // Route::get('/import', [ClientController::class, 'showImportForm'])->name('admin.leads.import');
        // Route::post('/import', [ClientController::class, 'importLeads'])->name('admin.leads.import.store');
        // Route::get('/import/sample', [ClientController::class, 'downloadSampleExcel'])->name('admin.leads.import.sample');
        Route::get('/import', [ClientController::class, 'showImportForm'])
    ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
    ->name('admin.leads.import');

Route::post('/import', [ClientController::class, 'importLeads'])
    ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
    ->name('admin.leads.import.store');

Route::get('/import/sample', [ClientController::class, 'downloadSampleExcel'])
    ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
    ->name('admin.leads.import.sample');

        Route::post(
            '/{lead}/send-booking-confirmation-email',
            [LeadBookingConfirmationEmailController::class, 'send']
        )
            ->whereUuid('lead')
            ->name('admin.leads.booking-confirmation-email.send');

        Route::post(
            '/{lead}/generate-passenger-registration-link',
            [ClientController::class, 'generateLeadPassengerRegistrationLink']
        )
            ->whereUuid('lead')
            ->name('admin.leads.generate-passenger-registration-link');

        Route::get(
            '/{lead}/get-passenger-registration-link',
            [ClientController::class, 'getLeadPassengerRegistrationLink']
        )
            ->whereUuid('lead')
            ->name('admin.leads.get-passenger-registration-link');

        // Dynamic routes that expect a UUID lead identifier
        Route::get('/{lead}/edit', [ClientController::class, 'editLead'])
            ->whereUuid('lead')
            ->name('admin.leads.edit');

        Route::put('/{lead}', [ClientController::class, 'updateLead'])
            ->whereUuid('lead')
            ->name('admin.leads.update');
        Route::delete(
            '/{lead}/travel-segments/{segment}',
            [ClientController::class, 'destroyTravelSegment']
        )
            ->whereUuid('lead')
            ->whereUuid('segment')
            ->name('admin.leads.travel-segments.destroy');

        Route::delete('/{lead}', [ClientController::class, 'destroyLead'])
            ->whereUuid('lead')
            ->name('admin.leads.destroy');

            Route::get(
    '/{lead}/ai-score',
    [
        LeadAiScoreController::class,
        'show'
    ]
)
    ->whereUuid('lead')
    ->name(
        'admin.leads.ai-score.show'
    );

Route::post(
    '/{lead}/ai-score/analyse',
    [
        LeadAiScoreController::class,
        'analyse'
    ]
)
    ->whereUuid('lead')
    ->name(
        'admin.leads.ai-score.analyse'
    );

Route::post(
    '/{lead}/ai-score/retry',
    [
        LeadAiScoreController::class,
        'retry'
    ]
)
    ->whereUuid('lead')
    ->name(
        'admin.leads.ai-score.retry'
    );

        Route::get('/{lead}/follow-up/create', [ClientController::class, 'createLeadFollowUp'])
            ->whereUuid('lead')
            ->name('admin.leads.follow-up.create');

        Route::put('/{lead}/extra-services', [ClientController::class, 'saveExtraServiceQuote'])
            ->whereUuid('lead')->middleware('role:SALES_ROLES,OPERATIONS_ROLES,OWNER,SUPER_ADMIN')
            ->name('admin.leads.extra-services.update');
        Route::post('/{lead}/follow-up', [ClientController::class, 'storeLeadFollowUp'])
            ->whereUuid('lead')
            ->name('admin.leads.follow-up.store');
        Route::post('/{lead}/status', [ClientController::class, 'updateLeadStatus'])
            ->whereUuid('lead')->middleware('role:OWNER')->name('admin.leads.status.update');
    });

    Route::get('admin/leads/export', [ClientController::class, 'exportLeads'])
        ->middleware('role:SUPER_ADMIN,HR')->name('admin.leads.export');
    Route::get('admin/leads/request-search', [LeadTransferController::class, 'search'])
        ->middleware(['role:SUPER_ADMIN,SALES_ROLES', 'throttle:30,1'])->name('admin.leads.request-search');

    // Airpoints integration routes
    Route::post('admin/airpoints/check-user-points', [ClientController::class, 'checkUserPoints'])
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
        ->name('admin.airpoints.check-user-points');

    Route::get('admin/dnp-leads', [ClientController::class, 'getDnpLeads'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,HR,OWNER')->name('admin.leads.dnp');
    Route::get('admin/dnp-leads/export', [ClientController::class, 'exportDnpLeads'])->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.leads.dnp.export');

    Route::post('admin/payments/{payment}/reverse', [\App\Http\Controllers\CustomerPaymentReversalController::class, 'store'])
        ->whereUuid('payment')->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.customer-payments.reverse');
    // T-064: separate Delete Payment (View Lead -> Payment History). Actual Super Admin only;
    // a role: middleware would admit Owner through the Super Admin alias, so a gate is used.
    Route::post('admin/payments/{payment}/delete', [\App\Http\Controllers\CustomerPaymentDeletionController::class, 'store'])
        ->whereUuid('payment')->middleware('can:delete-customer-payment')->name('admin.customer-payments.delete');

    // Separate follow-ups group
    Route::prefix('admin/followups')->group(function () {
        Route::get('files/{filename}', [FollowupFileController::class, 'show'])
            ->where('filename', '[^/]+')
            ->name('admin.followups.file');
        Route::put('{followup}/update-image', [ClientController::class, 'updateImage'])
            ->name('admin.followups.update-image');
        // Allow super-admin to delete payment-related followups (partial/full) via a dedicated endpoint
        Route::delete('{followup}', [ClientController::class, 'destroyFollowup'])
            ->name('admin.followups.destroy');
    });
    // ===============================
    // Vendor Routes
    // ===============================
    Route::prefix('admin/vendors')->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->group(function () {
        Route::get('/', [VendorController::class, 'index'])->name('admin.vendors.index');
        Route::get('/create', [VendorController::class, 'create'])->name('admin.vendors.create');
        Route::post('/', [VendorController::class, 'store'])->name('admin.vendors.store');
        Route::get('/get-service-products', [VendorController::class, 'getServiceProducts'])
            ->name('admin.vendors.get-service-products');
        // Use whereUuid() to force UUID format in these bindings
        Route::get('/{vendor}/edit', [VendorController::class, 'edit'])
            ->name('admin.vendors.edit');

        Route::put('/{vendor}', [VendorController::class, 'update'])
            ->name('admin.vendors.update');

        Route::get('/{vendor}', [VendorController::class, 'view'])
            ->name('admin.vendors.view');

        Route::get('/{vendor}/view-modal', [VendorController::class, 'viewModal'])
            ->name('admin.vendors.view-modal');

        Route::delete('/{vendor}', [VendorController::class, 'destroy'])
            ->name('admin.vendors.destroy');

        Route::patch('/toggle-status/{vendor}', [VendorController::class, 'toggleStatus'])
            ->name('admin.vendors.toggle-status');

        // AJAX routes for location dropdowns
        Route::get('/states/{countryId}', [VendorController::class, 'getStatesByCountry'])
            ->whereUuid('countryId')
            ->name('admin.vendors.getStatesByCountry');

        Route::get('/cities/{stateId}', [VendorController::class, 'getCitiesByState'])
            ->whereUuid('stateId')
            ->name('admin.vendors.getCitiesByState');
    });

    Route::get('/get-cities/{countryId}', [ClientController::class, 'getCitiesByCountry'])
    ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,OWNER')
    ->whereUuid('countryId')
    ->name('admin.clients.cities');

    Route::post('/change-password', [UserController::class, 'updatePassword'])->name('user.password.update');
    Route::get('change-password', [UserController::class, 'showChangePasswordForm'])->name('password.change');


    Route::get('/payment-detail', function () {
        return view('admin.pages.payments.payment-details');
    })->middleware('role:ADMIN_ROLES');

    Route::get('/leads-payment-detail', function () {
        return view('admin.pages.accounts.leads-payment-details');
    })->middleware('role:ADMIN_ROLES');

    Route::get('/booking-detail', function () {
        return view('admin.pages.bookings.booking-details');
    })->middleware('role:ADMIN_ROLES');
    Route::get('/generate-invoice', function () {
        return view('admin.pages.bookings.booking-invoice-pdf');
    })->middleware('role:ADMIN_ROLES');

    Route::get('/voucher', function () {
        return view('admin.pages.voucher.voucher');
    })->middleware('role:ADMIN_ROLES');

    // Payment Review Routes
    Route::prefix('admin/account')->group(function () {
        Route::get('/dashboard', [AccountsHomeController::class, 'index'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OWNER')
            ->name('admin.account.dashboard');
            Route::get('/exceptional/pending-count', [ExceptionalController::class, 'pendingBadgeCount'])
    ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
    ->name('admin.account.exceptional.pending-count');
        // Exceptional Dashboard
        Route::get('/exceptional', [ExceptionalController::class, 'index'])->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.account.exceptional');
        Route::post('/exceptional/{followupId}/update-total', [ExceptionalController::class, 'updateTotal'])->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.account.exceptional.update-total');
        Route::post('/exceptional/create-refund-note', [ExceptionalController::class, 'createRefundNote'])->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.account.exceptional.create-refund-note');
        Route::post('/exceptional/{followupId}/add-to-sales', [ExceptionalController::class, 'addToSales'])->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.account.exceptional.add-to-sales');
        Route::get('/payment-review', [PaymentReviewController::class, 'index'])->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.account.payment-review');
        Route::get('/payment-review/{id}', [PaymentReviewController::class, 'show'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-review.show');
        Route::post('/payment-review/{id}/approve', [PaymentReviewController::class, 'approve'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-review.approve');
        Route::post('/payment-review/{id}/reject', [PaymentReviewController::class, 'reject'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-review.reject');
        Route::post('/payment-review/{id}/approve-all', [PaymentReviewController::class, 'approveAll'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-review.approve-all');
        Route::post('/payment-review/{id}/reject-all', [PaymentReviewController::class, 'rejectAll'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-review.reject-all');
        Route::post('/payment-history/{id}/approve', [PaymentReviewController::class, 'approveHistory'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-history.approve');
        Route::post('/payment-history/{id}/reject', [PaymentReviewController::class, 'rejectHistory'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-history.reject');
        Route::get('/payment-review-export', [PaymentReviewController::class, 'export'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.payment-review.export');


       //vendor refund

        // Route::post(
        // '/admin/rides/ride-status/{ride}/save-vendor-refund',
        // [\App\Http\Controllers\RideController::class, 'saveVendorRefundFromRideStatus']
        // )->name('admin.rides.ride-status.save-vendor-refund');


        
        // Vendor Payments Routes
       Route::get('/vendor-payments', [VendorPaymentController::class, 'index'])
    ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')
    ->name('admin.account.vendor-payments');

        Route::get('/vendor-payments/export', [VendorPaymentController::class, 'export'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')
            ->name('admin.account.vendor-payments.export');

        Route::get('/vendor-payments/{id}', [VendorPaymentController::class, 'show'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')
            ->name('admin.account.vendor-payments.show');

        Route::post('/vendor-payments', [VendorPaymentController::class, 'storePayment'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES')
            ->name('admin.account.vendor-payments.store');

        Route::put('/vendor-payments/{id}/amount', [VendorPaymentController::class, 'updatePaymentAmount'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES')
            ->name('admin.account.vendor-payments.update-amount');

        // Invoice Routes
        Route::get(
        '/invoices/versions/{versionId}/download',
        [InvoiceController::class, 'downloadVersion']
        )
        ->whereUuid('versionId')
        ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
        ->name('admin.account.invoices.versions.download');
        Route::get('/invoices', [InvoiceController::class, 'index'])->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.account.invoices');
        Route::get('/invoices/{id}', [InvoiceController::class, 'show'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.invoices.show');
        Route::post('/invoices/{id}/generate', [InvoiceController::class, 'generateInvoice'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.invoices.generate');
        Route::post('/invoices/{id}/regenerate', [InvoiceController::class, 'regenerateInvoice'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OWNER')
            ->name('admin.account.invoices.regenerate');
        Route::put('/invoices/{id}/gst-info', [InvoiceController::class, 'updateGstInfo'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.invoices.update-gst-info');
        Route::post('/invoices/{id}/finalize', [InvoiceController::class, 'finalizeInvoice'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.invoices.finalize');
        Route::get('/invoices/{id}/pdf', [InvoiceController::class, 'generatePDF'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.invoices.pdf');
        Route::get('/invoices/{id}/download', [InvoiceController::class, 'downloadPDF'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.invoices.download');
        Route::get('/invoices/{id}/preview', [InvoiceController::class, 'previewHTML'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.account.invoices.preview');
    });

    Route::prefix('admin/services')
        ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
        ->group(function () {
        Route::get('/', [ServiceController::class, 'index'])->name('admin.services.index');
        Route::get('/create', [ServiceController::class, 'create'])->name('admin.services.create');
        Route::post('/', [ServiceController::class, 'store'])->name('admin.services.store');
        Route::get('/{service}/edit', [ServiceController::class, 'edit'])->name('admin.services.edit');
        Route::put('/{service}', [ServiceController::class, 'update'])->name('admin.services.update');
        Route::get('/{service}', [ServiceController::class, 'view'])->name('admin.services.view');
        Route::delete('/{service}', [ServiceController::class, 'destroy'])->name('admin.services.destroy');
        Route::patch('/toggle-status/{service}', [ServiceController::class, 'toggleStatus'])->name('services.toggle-status');
    });

    // ===============================
    // Admin Extra Services Routes
    // ===============================
    Route::prefix('admin/extra-services')
        ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
        ->group(function () {
        Route::get('/', [ExtraServiceController::class, 'index'])->name('admin.extra-services.index');
        Route::get('/create', [ExtraServiceController::class, 'create'])->name('admin.extra-services.create');
        Route::post('/', [ExtraServiceController::class, 'store'])->name('admin.extra-services.store');
        Route::get('/{extraService}/edit', [ExtraServiceController::class, 'edit'])->name('admin.extra-services.edit');
        Route::put('/{extraService}', [ExtraServiceController::class, 'update'])->name('admin.extra-services.update');
        Route::get('/{extraService}', [ExtraServiceController::class, 'view'])->name('admin.extra-services.view');
        Route::delete('/{extraService}', [ExtraServiceController::class, 'destroy'])->name('admin.extra-services.destroy');
        Route::patch('/toggle-status/{extraService}', [ExtraServiceController::class, 'toggleStatus'])->name('extra-services.toggle-status');
        Route::get('/{id}/view-modal', [ExtraServiceController::class, 'viewModal']);
    });

      // IVR Management - Super Admin access is enforced inside each controller.
    Route::prefix('admin/ivr')
        ->middleware('role:ADMIN_ROLES')
        ->name('admin.ivr.')
        ->group(function () {
        Route::get('/call-types', [IvrCallTypeController::class, 'index'])->name('call-types.index');
        Route::get('/call-types/create', [IvrCallTypeController::class, 'create'])->name('call-types.create');
        Route::post('/call-types', [IvrCallTypeController::class, 'store'])->name('call-types.store');
        Route::get('/call-types/{callType}', [IvrCallTypeController::class, 'show'])->name('call-types.show');
        Route::get('/call-types/{callType}/edit', [IvrCallTypeController::class, 'edit'])->name('call-types.edit');
        Route::put('/call-types/{callType}', [IvrCallTypeController::class, 'update'])->name('call-types.update');

        Route::get('/dtmf-rules', [IvrDtmfRuleController::class, 'index'])->name('dtmf-rules.index');
        Route::get('/dtmf-rules/create', [IvrDtmfRuleController::class, 'create'])->name('dtmf-rules.create');
        Route::post('/dtmf-rules', [IvrDtmfRuleController::class, 'store'])->name('dtmf-rules.store');
        Route::get('/dtmf-rules/{dtmfRule}', [IvrDtmfRuleController::class, 'show'])->name('dtmf-rules.show');
        Route::get('/dtmf-rules/{dtmfRule}/edit', [IvrDtmfRuleController::class, 'edit'])->name('dtmf-rules.edit');
        Route::put('/dtmf-rules/{dtmfRule}', [IvrDtmfRuleController::class, 'update'])->name('dtmf-rules.update');

        Route::get('/agents', [IvrAgentController::class, 'index'])->name('agents.index');
        Route::get('/agents/create', [IvrAgentController::class, 'create'])->name('agents.create');
        Route::post('/agents', [IvrAgentController::class, 'store'])->name('agents.store');
        Route::get('/agents/{agent}', [IvrAgentController::class, 'show'])->name('agents.show');
        Route::get('/agents/{agent}/edit', [IvrAgentController::class, 'edit'])->name('agents.edit');
        Route::put('/agents/{agent}', [IvrAgentController::class, 'update'])->name('agents.update');
    });

    Route::get('admin/operations/dashboard', [\App\Http\Controllers\OperationsHomeController::class, 'index'])
        ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES,OWNER')
        ->name('admin.operations.dashboard');

    Route::get('admin/operations/work-details', [OperationsDashboardController::class, 'workDetails'])
        ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES,HR,OWNER')
        ->name('admin.operations.work-details');

    Route::get('admin/operations', [OperationsDashboardController::class, 'index'])
        ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES,HR,OWNER')
        ->name('admin.operations.index');

    Route::get('admin/operations/reschedule-assessments', [\App\Http\Controllers\RescheduleAssessmentController::class, 'index'])
        ->middleware('role:OPERATIONS_ROLES,ACCOUNTS_ROLES,ADMIN_ROLES,OWNER')->name('admin.operations.reschedule-assessments.index');
    Route::post('admin/operations/reschedule-assessments/{case}', [\App\Http\Controllers\RescheduleAssessmentController::class, 'update'])
        ->middleware('role:OPERATIONS_ROLES,ACCOUNTS_ROLES,ADMIN_ROLES')->name('admin.operations.reschedule-assessments.update');

    Route::prefix('admin/operations')
        ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES,OWNER')
        ->group(function () {
            Route::get(
                '/queue/{type}',
                [OperationsDashboardController::class, 'queue']
            )->name('admin.operations.queue');

            Route::get(
                '/reschedules',
                [OperationsRescheduleController::class, 'index']
            )->name('admin.operations.reschedules.index');

            Route::get(
                '/reschedules/{ride}/edit',
                [OperationsRescheduleController::class, 'edit']
            )->name('admin.operations.reschedules.edit');

            Route::get('/reschedules/{ride}/conflicts', [OperationsRescheduleController::class, 'conflicts'])
                ->name('admin.operations.reschedules.conflicts');

            Route::post(
                '/reschedules/{ride}',
                [OperationsRescheduleController::class, 'update']
            )->name('admin.operations.reschedules.update');

            Route::post(
                '/reschedules/{ride}/cancel',
                [OperationsRescheduleController::class, 'cancel']
            )->name('admin.operations.reschedules.cancel');

            Route::post(
                '/case/{case}/start',
                [OperationsDashboardController::class, 'start']
            )->name('admin.operations.case.start');

            Route::post(
                '/case/{case}/complete',
                [OperationsDashboardController::class, 'complete']
            )->name('admin.operations.case.complete');

            Route::post(
                '/case/{case}/review-complete',
                [OperationsDashboardController::class, 'completeReview']
            )->name('admin.operations.case.review-complete');

            Route::post(
                '/case/{case}/image-collection-complete',
                [OperationsDashboardController::class, 'completeImageCollection']
            )->name('admin.operations.case.image-collection-complete');

            Route::post(
    '/case/{case}/review-cancel',
    [
        OperationsDashboardController::class,
        'cancelReview'
    ]
)->name(
    'admin.operations.case.review-cancel'
);


Route::post(
    '/case/{case}/image-collection-cancel',
    [
        OperationsDashboardController::class,
        'cancelImageCollection'
    ]
)->name(
    'admin.operations.case.image-collection-cancel'
);

            Route::get(
                '/case/{case}/follow-up/create',
                [OperationsFollowupController::class, 'create']
            )->name('admin.operations.followups.create');

            Route::post(
                '/case/{case}/follow-up',
                [OperationsFollowupController::class, 'store']
            )->name('admin.operations.followups.store');

            Route::get(
                '/history',
                [OperationsDashboardController::class, 'history']
            )->name('admin.operations.history');

            Route::get(
                '/customer-calls',
                [OperationsCallDashboardController::class, 'index']
            )->name('admin.operations.customer-calls.index');

            Route::post(
                '/leads/{lead}/assign',
                [OperationsLeadAssignmentController::class, 'store']
            )->name('admin.operations.leads.assign');

            Route::get(
                '/kpi',
                [OperationsKpiDashboardController::class, 'index']
            )->name('admin.operations.kpi');

            Route::post(
                '/kpi/manual-value',
                [OperationsKpiDashboardController::class, 'saveManualValue']
            )->name('admin.operations.kpi.manual-value');
        });

    Route::prefix('admin/operations/vendor-followups')
        ->name('admin.operations.vendor-followups.')
        ->group(function () {
            Route::get('/', [OperationsVendorFollowupController::class, 'index'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES,HR,OWNER')
                ->name('index');

            Route::get('/export', [OperationsVendorFollowupController::class, 'export'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES,HR,OWNER')
                ->name('export');

                            Route::post('/{case}/complete-bill', [OperationsVendorFollowupController::class, 'completeBill'])
                ->middleware('role:OPERATIONS_ROLES,SUPER_ADMIN')
                ->name('complete-bill');

            Route::get('/{case}/download-bill', [OperationsVendorFollowupController::class, 'downloadBill'])
                ->middleware('role:OPERATIONS_ROLES,ACCOUNTS_ROLES,SUPER_ADMIN,OWNER')
                ->name('download-bill');

            Route::get('/{case}', [OperationsVendorFollowupController::class, 'show'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES,HR,OWNER')
                ->name('show');

            Route::get('/lead/{lead}', [OperationsVendorFollowupController::class, 'redirectCreate'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES')
                ->name('create.redirect');

            Route::get('/lead/{lead}/create', [OperationsVendorFollowupController::class, 'create'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES')
                ->name('create');

            Route::post('/lead/{lead}', [OperationsVendorFollowupController::class, 'store'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES')
                ->name('store');

            Route::post('/{case}/reschedule', [OperationsVendorFollowupController::class, 'reschedule'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES')
                ->name('reschedule');

            Route::post('/{case}/complete', [OperationsVendorFollowupController::class, 'complete'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES')
                ->name('complete');

            Route::post('/{case}/cancel', [OperationsVendorFollowupController::class, 'cancel'])
                ->middleware('role:OPERATIONS_ROLES,ADMIN_ROLES')
                ->name('cancel');
        });
    Route::prefix('admin/client')
        ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES,OWNER')
        ->group(function () {
        Route::get('/', [ClientController::class, 'indexClient'])->name('admin.client.index');
        Route::get('/create', [ClientController::class, 'createClient'])
            ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
            ->name('admin.client.create');
        Route::post('/', [ClientController::class, 'storeClient'])
            ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
            ->name('admin.client.store');
        Route::get('/{client}/edit', [ClientController::class, 'editClient'])->name('admin.client.edit');
        // Route::post('/{client}', [ClientController::class, 'updateClient'])->name('admin.client.update');
        Route::patch('/{client}', [ClientController::class, 'updateClient'])->name('admin.client.update');
        Route::get('/{client}', [ClientController::class, 'viewClient'])->name('admin.client.view');
        Route::delete('/{client}', [ClientController::class, 'destroy'])
            ->middleware('role:SUPER_ADMIN')
            ->name('admin.client.destroy');
        Route::get('/{client}/data', [ClientController::class, 'getClientData'])->name('admin.client.data');
    });


    // ===============================
    // Admin User Roles Routes
    // ===============================
    Route::prefix('admin/user-types')
        ->middleware('role:SUPER_ADMIN')
        ->group(function () {
        Route::get('/', [UserTypeController::class, 'create'])->name('admin.user-types.create');
        Route::post('/', [UserTypeController::class, 'store'])->name('admin.user-types.store');
        Route::get('/edit/{id}', [UserTypeController::class, 'edit'])->name('admin.user-types.edit');
        Route::put('/update/{id}', [UserTypeController::class, 'update'])->name('admin.user-types.update');
        Route::post('/{id}/toggle-status', [UserTypeController::class, 'toggleStatus'])->name('admin.user-types.toggle-status');
    });


    // ===============================
    // Admin Follow-Up Status Routes
    // ===============================
    Route::prefix('admin/upcoming-follow-up')->group(function () {
        Route::get('/', [UpcomingFollowUpController::class, 'index'])->middleware('role:ADMIN_ROLES,SALES_ROLES,HR,OWNER')->name('admin.upcoming-follow-up.index');
        Route::post('/toggle', [UpcomingFollowUpController::class, 'toggleStatus'])
            ->middleware('role:ADMIN_ROLES,SALES_ROLES,OPERATIONS_ROLES')
            ->name('admin.upcoming-follow-up.toggle');
    });


    Route::prefix('admin/users')
    ->middleware('role:ADMIN_ROLES,OWNER,HR')
    ->group(function () {
        Route::get('/', [UserController::class, 'index'])->middleware('role:ADMIN_ROLES,OWNER,HR')->name('admin.users.index');
        Route::get('/create', [UserController::class, 'create'])->name('admin.users.create');
        Route::post('/', [UserController::class, 'store'])->name('admin.users.store');
        Route::get('/get-user-for-edit', [UserController::class, 'getUserforEdit'])->name('admin.users.getUserforEdit');
        Route::get('/active', [UserController::class, 'getActiveUsers'])->name('admin.users.active');
        Route::get('/{user}/edit', [UserController::class, 'edit'])->name('admin.users.edit');
        Route::put('/{user}', [UserController::class, 'update'])->name('admin.users.update');
        Route::get('/{user}', [UserController::class, 'show'])->name('admin.users.view');
        Route::delete('/{user}', [UserController::class, 'destroy'])->name('admin.users.destroy');
        Route::get('/user-types/hierarchy', [UserController::class, 'getUserTypeHierarchy'])->name('admin.users.user-types.hierarchy');
        Route::get('/user-types/by-parent', [UserController::class, 'getUserTypesByParent'])->name('admin.users.user-types.by-parent');
        Route::get('/user-types/hierarchy-path', [UserController::class, 'getUserTypeHierarchyPath'])->name('admin.users.user-types.hierarchy-path');
        Route::patch('/toggle-status/{user}', [UserController::class, 'toggleStatus'])->name('admin.users.toggle-status');
    });

    // Target Master Routes
    Route::prefix('admin/targets')
    ->middleware('role:ADMIN_ROLES,SALES_ROLES,HR')
    ->group(function () {
        Route::get('/', [TargetController::class, 'index'])->name('admin.targets.index');
        Route::get('/create', [TargetController::class, 'create'])->name('admin.targets.create');
        Route::post('/', [TargetController::class, 'store'])->name('admin.targets.store');

        // AJAX Routes - Must be before parameterized routes
        Route::get('/download-incentive', [TargetController::class, 'downloadIncentive'])->name('admin.targets.download-incentive');
        Route::get('/incentives', [TargetController::class, 'incentives'])->middleware('role:SUPER_ADMIN,HR')->name('admin.targets.incentives');
        Route::get('/data/table', [TargetController::class, 'getTargetsData'])->name('admin.targets.data');
        Route::get('/data/sales-executives', [TargetController::class, 'getSalesExecutivesData'])->name('admin.targets.sales-executives');

        Route::get('/{target}', [TargetController::class, 'show'])->name('admin.targets.show');
        Route::get('/{target}/edit', [TargetController::class, 'edit'])->name('admin.targets.edit');
        Route::put('/{target}', [TargetController::class, 'update'])->name('admin.targets.update');
        Route::delete('/{target}', [TargetController::class, 'destroy'])->name('admin.targets.destroy');
    });

    //notification master routes (Super Admin only; recipients still receive emails/WhatsApp as before)
   Route::prefix('admin')
    ->name('admin.')
    ->middleware('role:SUPER_ADMIN')
    ->group(function () {

        Route::get('/notification-master', [NotificationMasterController::class, 'index'])
            ->name('notification-master.index');

        Route::get('/notification-master/create', [NotificationMasterController::class, 'create'])
            ->name('notification-master.create');

        Route::post('/notification-master', [NotificationMasterController::class, 'store'])
            ->name('notification-master.store');

        Route::get('/notification-master/{id}/edit', [NotificationMasterController::class, 'edit'])
            ->name('notification-master.edit');

        Route::put('/notification-master/{id}', [NotificationMasterController::class, 'update'])
            ->name('notification-master.update');

        Route::delete('/notification-master/{id}', [NotificationMasterController::class, 'destroy'])
            ->middleware('role:SUPER_ADMIN')
            ->name('notification-master.destroy');
    });

    // Sales Executive Management Routes
    Route::prefix('admin/sales-executive-management')->middleware('role:ADMIN_ROLES,SALES_ROLES')->group(function () {
        Route::get('/', [\App\Http\Controllers\SalesExecutiveManagementController::class, 'index'])->name('admin.sales-executive-management.index');
        Route::post('/', [\App\Http\Controllers\SalesExecutiveManagementController::class, 'store'])->name('admin.sales-executive-management.store');
        Route::delete('/{id}', [\App\Http\Controllers\SalesExecutiveManagementController::class, 'destroy'])->name('admin.sales-executive-management.destroy');
        Route::get('/api/assigned-executives', [\App\Http\Controllers\SalesExecutiveManagementController::class, 'getAssignedSalesExecutives'])->name('admin.sales-executive-management.assigned-executives');
    });

    Route::prefix('admin/products')
        ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
        ->group(function () {
        Route::get('/', [ProductController::class, 'index'])->name('admin.products.index');
        Route::get('/create', [ProductController::class, 'create'])->name('admin.products.create');
        Route::post('/', [ProductController::class, 'store'])->name('admin.products.store');
        Route::get('/{product}/edit', [ProductController::class, 'edit'])->name('admin.products.edit');
        Route::put('/{product}', [ProductController::class, 'update'])->name('admin.products.update');
        Route::get('/{product}', [ProductController::class, 'show'])->name('admin.products.view');
        Route::patch('/{product}/toggle-status', [ProductController::class, 'toggleStatus'])->name('admin.products.toggle-status');
        Route::post('/users-by-products', [ProductController::class, 'getUsersByProducts'])->name('admin.products.users-by-products');
        Route::delete('/{product}', [ProductController::class, 'destroy'])->name('admin.products.destroy');
    });

    // Product Sync to Airpoints
    Route::prefix('admin/product-sync')
        ->middleware('role:ADMIN_ROLES,SENIOR_OPERATIONS_MANAGER,OPERATIONS_MANAGER')
        ->group(function () {
        Route::get('/', [ProductSyncController::class, 'index'])->name('admin.product-sync.index');
        Route::post('/sync', [ProductSyncController::class, 'syncProducts'])->name('admin.product-sync.sync');
    });

    Route::prefix('admin/service-addresses')
        ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
        ->group(function () {
        Route::get('/', [ServiceAddressController::class, 'index'])->name('admin.service-addresses.index');
        Route::get('/create', [ServiceAddressController::class, 'create'])->name('admin.service-addresses.create');
        Route::post('/', [ServiceAddressController::class, 'store'])->name('admin.service-addresses.store');
        Route::get('/get-services-by-product/{productId}', [ServiceAddressController::class, 'getServicesByProduct'])
            ->whereUuid('productId')
            ->name('admin.service-addresses.services-by-product');
        Route::get('/{id}/edit', [ServiceAddressController::class, 'edit'])->name('admin.service-addresses.edit');
        Route::put('/{id}', [ServiceAddressController::class, 'update'])->name('admin.service-addresses.update');
        Route::get('/{address}', [ServiceAddressController::class, 'show'])->name('admin.service-addresses.view');
        Route::patch('/{address}/toggle-status', [ServiceAddressController::class, 'toggleStatus'])->name('admin.service-addresses.toggle-status');
        Route::get('/states/{countryId}', [ServiceAddressController::class, 'getStatesByCountry']);
        Route::get('/cities/{stateId}', [ServiceAddressController::class, 'getCitiesByState']);
        Route::get('/{id}/view-modal', [ServiceAddressController::class, 'viewModal']);
        Route::get('/{id}/edit-details', [ServiceAddressController::class, 'getEditDetails'])
            ->name('admin.service-addresses.edit-details');
    });

    Route::prefix('admin/vouchers')->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')->group(function () {
        Route::get('/', [VoucherController::class, 'index'])
            ->name('admin.vouchers.index');

        Route::get('/{voucher_id}/pdf', [VoucherController::class, 'generateVoucherPdf'])
            ->name('admin.vouchers.pdf');

        Route::get('/generate/{lead_id}', [VoucherController::class, 'showVoucherForm'])
            ->name('admin.vouchers.generate');

        Route::get('/form/{lead_id}', [VoucherController::class, 'showVoucherForm'])
            ->name('admin.vouchers.form');

        Route::post('/store', [VoucherController::class, 'storeVoucher'])
            ->name('admin.vouchers.store');

        Route::post('/get-service-addresses', [VoucherController::class, 'getServiceAddresses'])
            ->name('admin.vouchers.getServiceAddresses');

        Route::post('/{voucher_id}/send', [VoucherController::class, 'sendVoucherPdf'])
            ->name('admin.vouchers.send');

        Route::post('/{voucher_id}/send-whatsapp', [VoucherController::class, 'sendVoucherWhatsApp'])
            ->name('admin.vouchers.send-whatsapp');

        Route::post('/{voucher_id}/resend-registration-link', [VoucherController::class, 'resendRegistrationLink'])
            ->name('admin.vouchers.resend-registration-link');

        Route::post('/{voucher_id}/send-registration-whatsapp', [VoucherController::class, 'sendRegistrationLinkWhatsApp'])
            ->name('admin.vouchers.send-registration-whatsapp');

        Route::delete('/{voucher_id}/attachment', [VoucherController::class, 'deleteAttachment'])
            ->name('admin.vouchers.delete-attachment');
    });

    Route::prefix('admin/rides')->group(function () {
        Route::get('/upcoming-ride', [RideController::class, 'upcomingRides'])->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,SALES_ROLES,OWNER')->name('admin.rides.upcoming');
        Route::get('/api/calendar-events', [RideController::class, 'getCalendarEvents'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,SALES_ROLES,OWNER')
            ->name('admin.rides.calendar.events');
        Route::get('/api/ride-details/{rideId}', [RideController::class, 'getRideDetails'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,SENIOR_SALES_MANAGER,SALES_MANAGER,OWNER')
            ->name('admin.rides.details');
        if (app()->environment('local')) {
            Route::get('/debug/test-data', [RideController::class, 'debugTestData'])
                ->middleware('role:ADMIN_ROLES')
                ->name('admin.rides.debug');
        }

        // Ride Status Routes
        Route::get('/ride-status', [RideController::class, 'rideStatus'])->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')->name('admin.rides.ride-status');
        Route::get('/ride-status/export', [RideController::class, 'exportRideStatus'])->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')->name('admin.rides.ride-status.export');

        Route::get('/ride-status/{rideId}/details', [RideController::class, 'getRideStatusDetails'])
    ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES,OWNER')
    ->name('admin.rides.ride-status.details');

        Route::post('/ride-status/{rideId}/update-status', [RideController::class, 'updateRideStatus'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
            ->name('admin.rides.ride-status.update-status');

        Route::post('/ride-status/{rideId}/update-dates', [RideController::class, 'updateRideDates'])
            ->middleware('role:ADMIN_ROLES,OPERATIONS_ROLES')
            ->name('admin.rides.ride-status.update-dates');

        Route::post('/ride-status/{rideId}/generate-refund', [RideController::class, 'generateRefundNote'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.rides.ride-status.generate-refund');

        Route::post('/rides/{rideId}/send-refund-email', [RideController::class, 'sendRefundEmail'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.rides.ride-status.send-refund-email');

        Route::post('/ride-status/{rideId}/generate-invoice', [RideController::class, 'generateInvoice'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES')
            ->name('admin.rides.ride-status.generate-invoice');
        Route::post('/ride-status/{rideId}/save-refund', [RideController::class, 'saveRefundFromRideStatus'])->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')->name('admin.rides.ride-status.save-refund');

        // Two-step customer refund processing. The controller repeats authorization
        // checks so direct requests cannot rely on UI visibility alone.
        Route::get('/ride-status/{rideId}/customer-refund', [CustomerRefundTwoStepController::class, 'show'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.rides.customer-refund.two-step.show');
        Route::post('/ride-status/{rideId}/customer-refund/assessment', [CustomerRefundTwoStepController::class, 'assessment'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.rides.customer-refund.two-step.assessment');
        Route::post('/ride-status/{rideId}/customer-refund/payment', [CustomerRefundTwoStepController::class, 'payment'])
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.rides.customer-refund.two-step.payment');
        Route::post(
            '/ride-status/{rideId}/customer-refund/payment/correct',
            [CustomerRefundTwoStepController::class, 'correctPayment']
        )
            ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
            ->name('admin.rides.customer-refund.two-step.correct-payment');
    Route::post(
    '/ride-status/{rideId}/save-vendor-refund',
    [RideController::class, 'saveVendorRefundFromRideStatus']
)
->middleware(
    'role:ADMIN_ROLES,OPERATIONS_ROLES,ACCOUNTS_ROLES'
)
->name(
    'admin.rides.ride-status.save-vendor-refund'
);
        });

        Route::get(
    '/vendor-refunds',
    [
        VendorPaymentController::class,
        'refundIndex'
    ]
)
// Operations use Operations > Vendor Refund instead of this account list.
->middleware(
    'role:ADMIN_ROLES,ACCOUNTS_ROLES,OWNER'
)
->name(
    'admin.account.vendor-refunds'
);

 Route::prefix('admin/refunds')
    ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER')
    ->group(function () {
        Route::get('/', [RefundController::class, 'index'])->name('admin.refunds.index');
        // Cancelled bookings without a ride record: same refund rules, keyed by the lead.
        Route::get('/without-ride', [\App\Http\Controllers\NoRideRefundController::class, 'index'])->name('admin.refunds.without-ride');
        Route::prefix('booking/{leadId}')->name('admin.refunds.booking.')->group(function () {
            Route::get('/', [\App\Http\Controllers\NoRideRefundController::class, 'show'])->whereUuid('leadId')->name('page');
            Route::get('/customer-refund', [CustomerRefundTwoStepController::class, 'show'])->whereUuid('leadId')->name('show');
            Route::post('/customer-refund/assessment', [CustomerRefundTwoStepController::class, 'assessment'])->whereUuid('leadId')->name('assessment');
            Route::post('/customer-refund/payment', [CustomerRefundTwoStepController::class, 'payment'])->whereUuid('leadId')->name('payment');
            Route::post('/customer-refund/payment/correct', [CustomerRefundTwoStepController::class, 'correctPayment'])->whereUuid('leadId')->name('correct-payment');
            Route::post('/vendor-refund', [RideController::class, 'saveVendorRefundWithoutRide'])->whereUuid('leadId')->name('vendor');
        });
        Route::get('/{followupId}/details', [RefundController::class, 'show'])->name('admin.refunds.show');
        Route::post('/store', [RefundController::class, 'store'])->name('admin.refunds.store');
        Route::get('/{refundId}/download', [RefundController::class, 'download'])->name('admin.refunds.download');
        Route::delete('/{refundId}/proof', [RefundController::class, 'deleteProof'])->name('admin.refunds.delete-proof');
        Route::post('/refunds/{refundId}/mark-done', [RefundController::class, 'markAsDone'])->name('admin.refunds.mark-done');
        Route::get('/{refundId}/invoice/pdf', [RefundController::class, 'generateRefundInvoice'])->name('admin.refunds.invoice.pdf');
        Route::get('/{refundId}/invoice/download', [RefundController::class, 'downloadRefundInvoice'])->name('admin.refunds.invoice.download');
        Route::get('/{refundId}/invoice/preview', [RefundController::class, 'previewRefundInvoice'])->name('admin.refunds.invoice.preview');
        // Approval tracking: Super Admin, Accounts and Operations only (checked in the controller).
        Route::post('/{refundId}/approval', [\App\Http\Controllers\RefundApprovalController::class, 'customer'])->name('admin.refunds.approval');
        Route::post('/vendor/{vendorPayment}/approval', [\App\Http\Controllers\RefundApprovalController::class, 'vendor'])->name('admin.refunds.vendor-approval');
    });

    Route::prefix('admin/report')
        ->middleware('role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER,SALES_ROLES,HR')
        ->group(function () {
        // Reports page: Super Admin only. Sales / Vendor / Profit-Loss / KPI reports keep the group's roles.
        Route::get('/', [ReportController::class, 'index'])->middleware('role:SUPER_ADMIN')->name('admin.report');
        Route::get('/sales', [ReportController::class, 'salesReport'])->name('admin.report.sales');
        Route::get('/sales/sales-persons-by-manager', [ReportController::class, 'getSalesPersonsByManager'])->name('admin.report.sales.persons-by-manager');
        Route::get('/sales/export', [ReportController::class, 'exportSalesReport'])->name('admin.report.sales.export');
        // Accounts can view and download the existing incentive ledger, but cannot edit targets or incentive settings.
        Route::get('/incentives', [TargetController::class, 'accountIncentives'])->name('admin.report.incentives');
        Route::get('/incentives/download', [TargetController::class, 'downloadAccountIncentive'])->name('admin.report.incentives.download');
        // Vendor report for account side (flat per-vendor view)
        Route::get('/vendor-payments', [ReportController::class, 'vendorReport'])->name('admin.report.vendor');
        Route::get('/vendor-payments/export', [ReportController::class, 'exportVendorReport'])->name('admin.report.vendor.export');
        // Profit/Loss report for account side
        Route::get('/profit-loss', [ReportController::class, 'profitLossReport'])->name('admin.report.profit-loss');
        Route::get('/profit-loss/export', [ReportController::class, 'exportProfitLossReport'])->name('admin.report.profit-loss.export');
        Route::get('/kpi', [ReportController::class, 'kpiReport'])->name('admin.report.kpi');
        Route::get('/kpi/export', [ReportController::class, 'exportKpiReport'])->name('admin.report.kpi.export');
        Route::get('/kpi/export-individual/{representative_id}', [ReportController::class, 'exportKpiReportIndividual'])->name('admin.report.kpi.export.individual');
        // Route::get('/kpi/work-done', [ReportController::class, 'workDone'])->name('admin.report.kpi.workDone');
    });
});
//Route::get('/home', [UserController::class, 'applyUuid'])->name('home')->middleware('auth');

Route::get('/clear-all', function () {
    Artisan::call('route:cache');
    Artisan::call('config:clear');
    Artisan::call('config:cache');
    Artisan::call('view:clear');
    return "Cleared All !";
})->middleware('auth', 'role:ADMIN_ROLES');

// Public registration routes - constrain voucher to UUID so static segments like 'thanks' are not treated as voucher id
Route::get('/voucher/register/thanks', [\App\Http\Controllers\RegistrationController::class, 'thanks'])->name('voucher.register.thanks');
Route::get('/voucher/register/{voucher}/{token?}', [\App\Http\Controllers\RegistrationController::class, 'showForm'])
    ->whereUuid('voucher')
    ->name('voucher.register.form');
Route::post('/voucher/register/{voucher}', [\App\Http\Controllers\RegistrationController::class, 'store'])
    ->whereUuid('voucher')
    ->name('voucher.register.store');

// Pre-voucher registration routes (for collecting passenger details before voucher creation)
Route::get('/lead/register/thanks', [\App\Http\Controllers\PreVoucherRegistrationController::class, 'thanks'])->name('lead.register.thanks');
Route::get('/r/{slug}', [\App\Http\Controllers\PreVoucherRegistrationController::class, 'redirectBySlug'])
    ->where('slug', '[A-Za-z0-9_-]{4,64}')
    ->name('lead.register.short');
Route::get('/lead/register/{lead}/{token?}', [\App\Http\Controllers\PreVoucherRegistrationController::class, 'showForm'])
    ->whereUuid('lead')
    ->name('lead.register.form');
Route::post('/lead/register/{lead}', [\App\Http\Controllers\PreVoucherRegistrationController::class, 'store'])
    ->whereUuid('lead')
    ->name('lead.register.store');

//  Route::get('/test-msg', [\App\Http\Controllers\VoucherController::class, 'sendTestMessage'])->name('test.msg');
