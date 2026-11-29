<?php

use App\Http\Controllers\Webhooks\MidtransWebhookController;
use App\Http\Controllers\Webhooks\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

// Outside the web group: no session, cookies or CSRF. The controller authenticates Telegram's secret header.
Route::post('/webhooks/telegram', TelegramWebhookController::class)->name('webhooks.telegram');

// Midtrans notifications carry a SHA-512 signature over the order id, status code,
// gross amount and server key; the controller verifies it before storing anything.
Route::post('/webhooks/midtrans', MidtransWebhookController::class)->name('webhooks.midtrans');
