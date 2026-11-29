<?php

namespace App\Support\Outbox\Handlers;

use App\Contracts\OutboxHandler;
use App\Contracts\PaymentGateway;
use App\Enums\PaymentState;
use App\Exceptions\Outbox\OutboxPermanentException;
use App\Exceptions\Outbox\OutboxRetryableException;
use App\Exceptions\Outbox\OutboxSkippedException;
use App\Models\OutboxMessage;
use App\Models\Payment;
use App\Support\Payments\MidtransGatewayException;

final class MidtransExpireHandler implements OutboxHandler
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    public function handle(OutboxMessage $message): void
    {
        if (config('booking.online_payments_enabled') !== true) {
            throw new OutboxSkippedException('disabled');
        }

        $paymentId = $message->payload['payment_id'] ?? null;

        if (! is_int($paymentId) || $paymentId <= 0) {
            throw new OutboxPermanentException('payload');
        }

        $payment = Payment::query()->find($paymentId);

        if (! $payment instanceof Payment) {
            throw new OutboxPermanentException('payment_missing');
        }

        // Cancelled is expected: customer cancel closes the local payment first, then expires the Snap order.
        if (! in_array($payment->state, [PaymentState::PendingIntent, PaymentState::AwaitingCustomer, PaymentState::Expired, PaymentState::Failed, PaymentState::Cancelled], true)) {
            throw new OutboxSkippedException('not_open');
        }

        try {
            $this->gateway->expireTransaction($payment->provider_order_id);
        } catch (MidtransGatewayException $exception) {
            if ($exception->permanent()) {
                throw new OutboxPermanentException($exception->errorCode() ?? 'gateway');
            }

            throw new OutboxRetryableException($exception->errorCode() ?? 'gateway');
        }
    }
}
