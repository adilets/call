<?php

use App\Http\Controllers\CardWebhookController;
use App\Http\Middleware\VerifyPayEasyTransaction;
use App\Http\Controllers\CardToUsdtWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ZelleWebhookController;
use App\Http\Controllers\VenmoWebhookController;
use App\Http\Controllers\AirwallexWebhookController;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Payment notifications from PayEasy. Each one is checked against PayEasy with the
// order's client key (VerifyPayEasyTransaction) before it can touch the order.
Route::middleware(VerifyPayEasyTransaction::class)->group(function () {
    Route::post('/webhooks/zelle', ZelleWebhookController::class)->name('webhooks.zelle');
    Route::post('/webhooks/venmo', VenmoWebhookController::class)->name('webhooks.venmo');
    Route::post('/webhooks/card', CardWebhookController::class)->name('webhooks.card');
    Route::post('/webhooks/airwallex', AirwallexWebhookController::class)->name('webhooks.airwallex');
    Route::post('/webhooks/cardtousdt', CardToUsdtWebhookController::class)->name('webhooks.cardtousdt');
});
