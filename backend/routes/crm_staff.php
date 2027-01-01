<?php

/*
 * CRM lead to cash, staff side (Jan 2027). Included from routes/api.php inside the
 * signed-in (auth:sanctum) group. Who may use each route is checked in the controllers
 * (FyndMyTrip staff: every account; a white-label partner admin: its own).
 *
 *   Leads:             /leads/{id} details, update (stage, owner, follow-up), notes, convert to prospect, quote
 *   Payment requests:  list, make (and send), send again, cancel, visa price for a country
 */

use App\Http\Controllers\Api\Crm\LeadPipelineController;
use App\Http\Controllers\Api\Crm\PaymentRequestController;
use Illuminate\Support\Facades\Route;

Route::post('/leads', [LeadPipelineController::class, 'store'])->middleware('throttle:60,1,crm-leads-store');
Route::prefix('leads/{id}')->whereNumber('id')->controller(LeadPipelineController::class)->group(function () {
    Route::get('/', 'show');
    Route::put('/', 'update');
    Route::post('/notes', 'note')->middleware('throttle:120,1,crm-leads-notes');
    Route::post('/convert', 'convert');
    Route::post('/quote', 'quote')->middleware('throttle:60,1,crm-leads-quote');
});

Route::controller(PaymentRequestController::class)->group(function () {
    Route::get('/payment-requests', 'index');
    Route::get('/payment-requests/visa-price', 'visaPrice');
    Route::get('/payment-requests/form-options', 'formOptions');
    Route::post('/payment-requests', 'store')->middleware('throttle:60,1,crm-pay-store');
    Route::get('/payment-requests/{id}', 'show')->whereNumber('id');
    Route::post('/payment-requests/{id}/send', 'send')->whereNumber('id')->middleware('throttle:30,1,crm-pay-send');
    Route::post('/payment-requests/{id}/cancel', 'cancel')->whereNumber('id');
});
