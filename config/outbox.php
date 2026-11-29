<?php

use App\Support\Bookings\SendCustomerBookingNotice;
use App\Support\Outbox\Handlers\MidtransExpireHandler;
use App\Support\Outbox\Handlers\PaymentWebhookHandler;
use App\Support\Outbox\Handlers\RefundBookingPaymentHandler;
use App\Support\Outbox\Handlers\TelegramBookingNotificationHandler;
use App\Support\Outbox\Handlers\TelegramPaymentAlertHandler;
use App\Support\Telegram\TelegramCallbackAnswerHandler;
use App\Support\Telegram\TelegramDeclinePromptHandler;
use App\Support\Telegram\TelegramReplyHandler;
use App\Support\Telegram\TelegramUpdateHandler;

return [
    'events' => [
        // The handler key is stable: deliveries persist it, so it must never be
        // renamed. An explicitly configured empty map is valid and distinct from
        // an unknown event type.
        'booking.created' => [
            'telegram' => TelegramBookingNotificationHandler::class,
        ],
        // The customer's "request received" email for a booking they sent from the website.
        'booking.received' => [
            'customer' => SendCustomerBookingNotice::class,
        ],
        // Lifecycle events share booking.created's telegram key, so one handler owns the staff message: it edits
        // that message to the booking's current status.
        // customer: the customer's status email (C4c); booking.confirmed announces a settled online payment.
        'booking.approved' => [
            'telegram' => TelegramBookingNotificationHandler::class,
            'customer' => SendCustomerBookingNotice::class,
        ],
        'booking.confirmed' => [
            'telegram' => TelegramBookingNotificationHandler::class,
            'customer' => SendCustomerBookingNotice::class,
        ],
        'booking.cancelled' => [
            'telegram' => TelegramBookingNotificationHandler::class,
            'customer' => SendCustomerBookingNotice::class,
        ],
        'booking.completed' => [
            'telegram' => TelegramBookingNotificationHandler::class,
        ],
        'booking.no_show' => [
            'telegram' => TelegramBookingNotificationHandler::class,
            'customer' => SendCustomerBookingNotice::class,
        ],
        'telegram.update.received' => [
            'telegram' => TelegramUpdateHandler::class,
        ],
        'telegram.reply' => [
            'telegram' => TelegramReplyHandler::class,
        ],
        'telegram.callback.answer' => [
            'telegram' => TelegramCallbackAnswerHandler::class,
        ],
        'telegram.decline.prompt' => [
            'telegram' => TelegramDeclinePromptHandler::class,
        ],
        // Expires the abandoned Snap order in Midtrans after the 15-minute checkout window closes.
        'midtrans.expire' => [
            'midtrans' => MidtransExpireHandler::class,
        ],
        // Applies a stored Midtrans notification to its payment and booking.
        'payment.webhook.received' => [
            'payments' => PaymentWebhookHandler::class,
        ],
        // Runs the Midtrans refund API for a cancelled paid booking, with staff refund_due fallback.
        'payment.refund.process' => [
            'payments' => RefundBookingPaymentHandler::class,
        ],
        // Urgent staff notice when a refund falls back to manual processing.
        'telegram.payment.alert' => [
            'telegram' => TelegramPaymentAlertHandler::class,
        ],
        // The customer's refund status email once the refund is settled.
        'booking.refund_updated' => [
            'customer' => SendCustomerBookingNotice::class,
        ],
    ],
    'lease_seconds' => 300,
    'max_attempts' => 5,
    'backoff_seconds' => [60, 300, 900, 3600],
];
