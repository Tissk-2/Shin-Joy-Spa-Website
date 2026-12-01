<?php

namespace App\Support\Outbox\Handlers;

use App\Contracts\OutboxHandler;
use App\Exceptions\Outbox\OutboxPermanentException;
use App\Exceptions\Outbox\OutboxRetryableException;
use App\Exceptions\Outbox\OutboxSkippedException;
use App\Models\Booking;
use App\Models\OutboxMessage;
use App\Models\TelegramBookingMessage;
use App\Support\TelegramBookingSender;
use App\Support\TelegramDeliveryException;
use Illuminate\Support\Facades\Log;
use LogicException;

final class TelegramBookingNotificationHandler implements OutboxHandler
{
    public function __construct(private readonly TelegramBookingSender $sender) {}

    public function handle(OutboxMessage $message): void
    {
        if (! config('services.telegram.booking_notifications_enabled')) {
            throw new OutboxSkippedException('disabled');
        }

        $bookingId = $message->payload['booking_id'] ?? null;

        if (! is_int($bookingId) || $bookingId <= 0) {
            throw new OutboxPermanentException('payload');
        }

        $booking = Booking::query()->find($bookingId);

        if (! $booking instanceof Booking) {
            Log::error('Telegram booking notification failed permanently.', [
                'category' => 'booking_missing',
            ]);

            throw new OutboxPermanentException('booking_missing');
        }

        try {
            if ($message->type !== 'booking.created') {   // mutation H
                // An unpaid online checkout announces nothing, so a settlement can confirm a booking
                // staff have never seen; it gets the paid-confirmation card instead of a refresh.
                if ($message->type === 'booking.confirmed'
                    && $booking->payment_preference === 'online'
                    && ! $this->hasStaffMessage($booking)) {
                    $messageId = $this->sender->send($booking, paidConfirmation: true);

                    Log::info('Telegram booking notification sent.', [
                        'booking_reference' => $booking->reference,
                        'message_id' => $messageId,
                    ]);

                    return;
                }

                // A lifecycle event: bring the delivered message up to date instead of sending another one.
                // Manual staff bookings and bookings created while Telegram was off have no staff message to edit.
                $botToken = config('services.telegram.bot_token');
                $chatId = config('services.telegram.staff_chat_id');
                if (is_string($botToken) && trim($botToken) !== ''
                    && is_string($chatId) && trim($chatId) !== ''
                    && ! $this->hasStaffMessage($booking)) {
                    throw new OutboxSkippedException('no_message');
                }

                if (! $this->sender->refresh($booking)) {
                    throw new OutboxRetryableException('overtaken');
                }

                return;
            }

            $messageId = $this->sender->send($booking);

            // A decision that committed while this message was rendered or in flight found nothing to edit then.
            if (! $this->sender->refresh($booking, onlyIfBehind: true)) {   // mutation U
                throw new OutboxRetryableException('overtaken');
            }
        } catch (LogicException $exception) {
            // Only the sender's own permanent categories are absorbed; anything
            // else is unexpected and must stay retryable.
            if (! in_array($exception->getMessage(), ['configuration', 'formatting'], true)) {
                throw $exception;
            }

            Log::error('Telegram booking notification failed permanently.', [
                'category' => $exception->getMessage(),
                'booking_reference' => $booking->reference,
            ]);

            throw new OutboxPermanentException($exception->getMessage());
        } catch (TelegramDeliveryException $exception) {
            $category = $exception->httpStatus() === null ? 'network' : 'telegram_http';
            $context = [
                'category' => $category,
                'booking_reference' => $booking->reference,
            ];

            if ($exception->httpStatus() !== null) {
                $context['http_status'] = $exception->httpStatus();
            }

            if ($exception->telegramErrorCode() !== null) {
                $context['error_code'] = $exception->telegramErrorCode();
            }

            Log::warning('Telegram booking notification delivery failed.', $context);

            if ($exception->permanent()) {
                throw new OutboxPermanentException($category);
            }

            throw new OutboxRetryableException($category);
        }

        Log::info('Telegram booking notification sent.', [
            'booking_reference' => $booking->reference,
            'message_id' => $messageId,
        ]);
    }

    private function hasStaffMessage(Booking $booking): bool
    {
        $chatId = config('services.telegram.staff_chat_id');

        return is_string($chatId)
            && TelegramBookingMessage::query()
                ->where('booking_id', $booking->id)
                ->where('chat_id', $chatId)
                ->exists();
    }
}
