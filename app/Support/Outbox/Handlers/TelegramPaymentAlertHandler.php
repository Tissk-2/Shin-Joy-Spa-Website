<?php

namespace App\Support\Outbox\Handlers;

use App\Contracts\OutboxHandler;
use App\Exceptions\Outbox\OutboxPermanentException;
use App\Exceptions\Outbox\OutboxRetryableException;
use App\Exceptions\Outbox\OutboxSkippedException;
use App\Models\Booking;
use App\Models\OutboxMessage;
use App\Models\PaymentRefund;
use App\Support\TelegramClient;
use App\Support\TelegramDeliveryException;
use Illuminate\Support\Facades\Log;

final class TelegramPaymentAlertHandler implements OutboxHandler
{
    private const TRIGGERS = ['customer_cancel', 'staff_cancel', 'late_payment_after_expiry'];

    public function __construct(private readonly TelegramClient $client) {}

    public function handle(OutboxMessage $message): void
    {
        if (! config('services.telegram.booking_notifications_enabled')) {
            throw new OutboxSkippedException('disabled');
        }

        $bookingId = $message->payload['booking_id'] ?? null;
        $refundId = $message->payload['refund_id'] ?? null;
        $trigger = $message->payload['trigger'] ?? null;

        if (! is_int($bookingId) || $bookingId <= 0
            || ! is_int($refundId) || $refundId <= 0
            || ! is_string($trigger) || ! in_array($trigger, self::TRIGGERS, true)) {
            throw new OutboxPermanentException('payload');
        }

        $refund = PaymentRefund::query()->with('booking')->find($refundId);

        if (! $refund instanceof PaymentRefund
            || $refund->booking_id !== $bookingId
            || $refund->trigger !== $trigger
            || ! $refund->booking instanceof Booking) {
            throw new OutboxPermanentException('refund_missing');
        }

        $botToken = config('services.telegram.bot_token');
        $chatId = config('services.telegram.staff_chat_id');

        if (! is_string($botToken) || trim($botToken) === ''
            || ! is_string($chatId) || trim($chatId) === '') {
            throw new OutboxPermanentException('configuration');
        }

        $threadId = config('services.telegram.message_thread_id');
        $threadId = is_int($threadId) || (is_string($threadId) && ctype_digit($threadId)) ? (int) $threadId : null;

        try {
            $this->client->sendMessage($this->format($refund), $chatId, $threadId);
        } catch (TelegramDeliveryException $exception) {
            $category = $exception->httpStatus() === null ? 'network' : 'telegram_http';
            $context = [
                'category' => $category,
                'booking_reference' => $refund->booking->reference,
                'refund_id' => $refund->getKey(),
            ];

            if ($exception->httpStatus() !== null) {
                $context['http_status'] = $exception->httpStatus();
            }

            if ($exception->telegramErrorCode() !== null) {
                $context['error_code'] = $exception->telegramErrorCode();
            }

            Log::warning('Telegram payment alert delivery failed.', $context);

            if ($exception->permanent()) {
                throw new OutboxPermanentException($category);
            }

            throw new OutboxRetryableException($category);
        }

        Log::info('Telegram payment alert sent.', [
            'booking_reference' => $refund->booking->reference,
            'refund_id' => $refund->getKey(),
        ]);
    }

    private function format(PaymentRefund $refund): string
    {
        $reason = match ($refund->trigger) {
            'late_payment_after_expiry' => 'Payment arrived after the checkout expired.',
            'staff_cancel' => 'A paid booking was cancelled by staff.',
            'customer_cancel' => 'A paid booking was cancelled by the customer.',
            default => 'A refund needs manual processing.',
        };

        return implode("\n", [
            'URGENT — REFUND NEEDS MANUAL ACTION',
            '',
            'Booking: '.$refund->booking->reference,
            'Reason: '.$reason,
            'Amount: Rp '.number_format((int) $refund->amount_idr, 0, ',', '.'),
            'Refund: #'.$refund->getKey(),
            '',
            'Mark it refunded: '.rtrim((string) config('app.url'), '/').'/admin/bookings/'.$refund->booking->reference,
        ]);
    }
}
