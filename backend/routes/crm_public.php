<?php

/*
 * CRM payment link, customer side (no sign-in): the 40-character link is the key.
 * Included from routes/api.php inside the public (tenant) group. The two writes carry the
 * bot check like every public write (the portal's API client adds the human pass).
 */

use App\Http\Controllers\Api\Crm\PublicPaymentRequestController;
use Illuminate\Support\Facades\Route;

Route::prefix('public/pay/{token}')->where(['token' => '[A-Za-z0-9]{40}'])->controller(PublicPaymentRequestController::class)->group(function () {
    Route::get('/', 'show')->middleware('throttle:60,1,crm-pay-show');
    Route::get('/status', 'status')->middleware('throttle:120,1,crm-pay-status');
    Route::post('/checkout', 'checkout')->middleware(['throttle:20,1,crm-pay-checkout', 'captcha']);
    Route::post('/complete', 'complete')->middleware(['throttle:20,1,crm-pay-complete', 'captcha']);
});
