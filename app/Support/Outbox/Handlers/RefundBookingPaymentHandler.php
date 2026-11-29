<?php

namespace App\Support\Outbox\Handlers;

use App\Actions\Payments\RefundBookingPayment;
use App\Contracts\OutboxHandler;
use App\Exceptions\Outbox\OutboxPermanentException;
use App\Exceptions\Outbox\OutboxRetryableException;
use App\Models\OutboxMessage;
use App\Support\Payments\MidtransGatewayException;

final class RefundBookingPaymentHandler implements OutboxHandler
{
    public function __construct(private readonly RefundBookingPayment $refund) {}

    public function handle(OutboxMessage $message): void
    {
        $bookingId = $message->payload['booking_id'] ?? null;
        $trigger = $message->payload['trigger'] ?? null;

        if (! is_int($bookingId) || $bookingId <= 0 || ! is_string($trigger) || $trigger === '') {
            throw new OutboxPermanentException('payload');
        }

        try {
            ($this->refund)($bookingId, $trigger);
        } catch (MidtransGatewayException $exception) {
            if ($exception->permanent()) {
                throw new OutboxPermanentException($exception->errorCode() ?? 'gateway');
            }

            throw new OutboxRetryableException($exception->errorCode() ?? 'gateway');
        }
    }
}
