<?php

namespace App\Http\Controllers\Webhooks;

use App\Contracts\PaymentGateway;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Support\Outbox\OutboxWriter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Throwable;

final class MidtransWebhookController
{
    private const MAX_BODY_BYTES = 65536;

    private const LIMITER_KEY = 'midtrans-webhook';

    private const LIMIT_PER_MINUTE = 300;

    public function __invoke(Request $request, PaymentGateway $gateway): Response
    {
        $serverKey = config('services.midtrans.server_key');
        if (
            config('booking.online_payments_enabled') !== true
            || ! is_string($serverKey) || trim($serverKey) === ''
            || ! Schema::hasTable('payment_webhook_events')
        ) {
            return response('', 503);
        }

        if (RateLimiter::tooManyAttempts(self::LIMITER_KEY, self::LIMIT_PER_MINUTE)) {
            return response('', 429, ['Retry-After' => (string) RateLimiter::availableIn(self::LIMITER_KEY)]);
        }

        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return response('', 413);
        }

        if (! $request->isJson()) {
            return response('', 415);
        }

        try {
            $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response('', 400);
        }

        if (! is_array($payload) || array_is_list($payload)) {
            return response('', 400);
        }

        foreach (['order_id', 'status_code', 'gross_amount', 'transaction_status', 'signature_key'] as $key) {
            if (! is_string($payload[$key] ?? null) || trim($payload[$key]) === '') {
                return response('', 400);
            }
        }

        $orderId = trim($payload['order_id']);
        $statusCode = $payload['status_code'];
        $gross = $payload['gross_amount'];
        $transactionStatus = $payload['transaction_status'];
        $transactionId = $payload['transaction_id'] ?? null;
        $fraudStatus = $payload['fraud_status'] ?? null;
        $currency = $payload['currency'] ?? 'IDR';

        if (
            mb_strlen($orderId) > 64
            || mb_strlen($statusCode) > 8
            || mb_strlen($gross) > 32
            || mb_strlen($transactionStatus) > 32
            || ($transactionId !== null && ! is_string($transactionId))
            || ($fraudStatus !== null && ! is_string($fraudStatus))
            || ! is_string($currency) || mb_strlen($currency) > 8
        ) {
            return response('', 400);
        }

        if (! $gateway->verifySignature($payload)) {
            return response('', 403);
        }

        $payment = Payment::query()
            ->where('provider_order_id', $orderId)
            ->orderByDesc('id')
            ->first();

        if (! $payment instanceof Payment) {
            return response('', 404);
        }

        if (
            strtoupper(trim($currency)) !== strtoupper((string) $payment->currency)
            || ! is_numeric($gross)
            || abs((float) $gross - (float) $payment->amount_idr) >= 0.005
        ) {
            return response('', 403);
        }

        // Midtrans may resend an identical notification; the hash identifies it.
        $hash = hash('sha256', implode('|', [
            $orderId,
            $statusCode,
            $transactionStatus,
            $transactionId ?? '',
            $gross,
            $fraudStatus ?? '',
            $currency,
        ]));

        try {
            DB::transaction(function () use ($payload, $payment, $hash, $orderId, $gross, $transactionStatus, $transactionId, $fraudStatus): void {
                $now = now();
                $inserted = DB::table('payment_webhook_events')->insertOrIgnore([
                    'provider' => 'midtrans',
                    'deduplication_hash' => $hash,
                    'provider_order_id' => mb_substr($orderId, 0, 64),
                    'provider_transaction_id' => $transactionId === null ? null : mb_substr($transactionId, 0, 100),
                    'transaction_status' => mb_substr($transactionStatus, 0, 32),
                    'fraud_status' => $fraudStatus === null ? null : mb_substr($fraudStatus, 0, 32),
                    'gross_amount' => mb_substr($gross, 0, 32),
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ((int) $inserted === 0) {
                    return;
                }

                $eventId = (int) PaymentWebhookEvent::query()->where('deduplication_hash', $hash)->value('id');

                app(OutboxWriter::class)->record(
                    'payment.webhook.received',
                    'payment.webhook.received:'.$eventId,
                    [
                        'booking_id' => (int) $payment->booking_id,
                        'payment_webhook_event_id' => $eventId,
                    ],
                );
            });
        } catch (Throwable $exception) {
            // A stored notification can be replayed by Midtrans; nothing was acknowledged.
            Log::error('midtrans.webhook.store_failed', ['exception' => $exception::class]);

            return response('', 503);
        }

        RateLimiter::hit(self::LIMITER_KEY, 60);

        return response('', 200);
    }
}
