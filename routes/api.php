<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\WhatCrmMessageController;
use App\Http\Controllers\Api\WhatCrmSendMessageController;
use App\Http\Controllers\Api\WhatsAppLeadController;
use App\Http\Controllers\Api\InstagramLeadController;
use App\Http\Controllers\Api\CallSummaryController;
use App\Http\Controllers\Api\WebsiteLeadWebhookController;
use App\Http\Controllers\Api\LeadApiController;
use App\Http\Controllers\Api\WebsiteCatalogProductController;
use App\Http\Controllers\Api\SkyrackDashboardController;
use App\Http\Middleware\VerifySkyrackToken;
use App\Http\Controllers\Api\GoogleChatPubSubController;
use App\Http\Controllers\Api\SkyrackLeadCancellationController;
use App\Http\Controllers\Api\N8nAttendanceController;
use App\Http\Controllers\Api\OperationsWhatCrmMessageController;
use App\Http\Middleware\VerifyOperationsWhatCrmWebhook;

require __DIR__ . '/msg91-webhooks.php';


/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Secure endpoints for external AI workflows (n8n, etc.)
Route::middleware(['verify.lead.key', 'throttle:60,1'])->group(function () {
    Route::get('/leads', [LeadApiController::class, 'index']);
    Route::post('/leads', [LeadApiController::class, 'store']);
});


Route::post(
    '/google-chat/pubsub',
    [
        GoogleChatPubSubController::class,
        'handle'
    ]
)
    ->name(
        'api.google-chat.pubsub'
    );

Route::post(
    '/website-leads',
    [
        WebsiteLeadWebhookController::class,
        'store',
    ]
)
->middleware([
    'website.lead.auth',
    'throttle:60,1',
])
->name(
    'api.website-leads.store'
);

Route::post(
    '/whatsapp-leads',
    [
        WhatsAppLeadController::class,
        'store'
    ]
)
->middleware('whatcrm.auth')
->name('api.whatsapp-leads.store');

Route::post(
    '/instagram-leads',
    [
        InstagramLeadController::class,
        'store'
    ]
)
->middleware('whatcrm.auth')
->name('api.instagram-leads.store');

Route::post(
    '/whatcrm/messages',
    [
        WhatCrmMessageController::class,
        'store'
    ]
)
->middleware('whatcrm.auth')
->name('api.whatcrm.messages.store');

Route::post(
    '/whatcrm/send-message',
    [
        WhatCrmSendMessageController::class,
        'store'
    ]
)
->middleware('whatcrm.auth')
->name('api.whatcrm.send-message.store');

Route::post(
    '/operations/whatcrm/messages',
    [
        OperationsWhatCrmMessageController::class,
        'store',
    ]
)
->middleware([
    VerifyOperationsWhatCrmWebhook::class,
    'throttle:120,1',
])
->name('api.operations.whatcrm.messages.store');

// Meta WhatsApp Cloud API webhook for the Sales number (catalog delivery
// statuses). Answers 404 unless META_WHATSAPP_WEBHOOK_ENABLED is approved.
Route::get(
    '/meta/whatsapp/webhook',
    [\App\Http\Controllers\Api\MetaWhatsAppWebhookController::class, 'verify']
)
->middleware([\App\Http\Middleware\VerifyMetaWhatsAppWebhook::class, 'throttle:60,1'])
->name('api.meta.whatsapp.webhook.verify');

Route::post(
    '/meta/whatsapp/webhook',
    [\App\Http\Controllers\Api\MetaWhatsAppWebhookController::class, 'receive']
)
->middleware([\App\Http\Middleware\VerifyMetaWhatsAppWebhook::class, 'throttle:600,1'])
->name('api.meta.whatsapp.webhook.receive');

Route::post(
    '/call-summaries',
    [
        CallSummaryController::class,
        'store'
    ]
)
->middleware(
    'call.summary.auth'
)
->name(
    'api.call-summaries.store'
);

Route::post(
    '/website-catalog/products',
    [
        WebsiteCatalogProductController::class,
        'store',
    ]
)
->middleware([
    'website.catalog.auth',
    'throttle:120,1',
])
->name(
    'api.website-catalog.products.store'
);


Route::prefix('skyrack')
    ->middleware(VerifySkyrackToken::class)
    ->group(function () {

        Route::get(
            '/today-followups',
            [SkyrackDashboardController::class, 'todayFollowups']
        );

        Route::get(
            '/daily-kpi-outreach',
            [SkyrackDashboardController::class, 'dailyKpiOutreach']
        );

        Route::post(
            '/leads/cancel',
            [SkyrackLeadCancellationController::class, 'store']
        )->name('api.skyrack.leads.cancel');
    });

    /*
|--------------------------------------------------------------------------
| n8n Attendance Integration
|--------------------------------------------------------------------------
*/

Route::prefix('n8n')
    ->middleware([
        'n8n.attendance.auth',
        'throttle:60,1',
    ])
    ->group(function () {

        // GET active CRM employees
        Route::get(
            '/employees/active',
            [N8nAttendanceController::class, 'employees']
        )->name('api.n8n.employees.active');

        // POST attendance records
        Route::post(
            '/attendance',
            [N8nAttendanceController::class, 'store']
        )->name('api.n8n.attendance.store');

    });
