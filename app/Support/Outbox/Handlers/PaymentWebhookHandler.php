<?php

namespace App\Support\Outbox\Handlers;

use App\Actions\Payments\ProcessMidtransNotification;
use App\Contracts\OutboxHandler;
use App\Exceptions\Outbox\OutboxPermanentException;
use App\Exceptions\Outbox\OutboxRetryableException;
use App\Exceptions\Outbox\OutboxSkippedException;
use App\Models\OutboxMessage;
use App\Models\PaymentWebhookEvent;
use App\Support\Payments\MidtransGatewayException;
use Illuminate\Validation\ValidationException;

final class PaymentWebhookHandler implements OutboxHandler
{
    public function __construct(private readonly ProcessMidtransNotification $process) {}

    public function handle(OutboxMessage $message): void
    {
        $eventId = $message->payload['payment_webhook_event_id'] ?? null;

        if (! is_int($eventId) || $eventId <= 0) {
            throw new OutboxPermanentException('payload');
        }

        $event = PaymentWebhookEvent::query()->find($eventId);

        if (! $event instanceof PaymentWebhookEvent) {
            throw new OutboxPermanentException('event_missing');
        }

        if ($event->processed_at !== null) {
            throw new OutboxSkippedException('processed');
        }

        try {
            ($this->process)($event);
        } catch (MidtransGatewayException $exception) {
            if ($exception->permanent()) {
                throw new OutboxPermanentException($exception->errorCode() ?? 'gateway');
            }

            throw new OutboxRetryableException($exception->errorCode() ?? 'gateway');
        } catch (ValidationException) {
            throw new OutboxPermanentException('validation');
        }
    }
}
