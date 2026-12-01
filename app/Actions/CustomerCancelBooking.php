<?php

namespace App\Actions;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RoomReservation;
use App\Models\User;
use App\Support\ActionContext;
use App\Support\Bookings\BookingMutation;
use App\Support\Bookings\BookingStateWriter;
use App\Support\Outbox\OutboxWriter;
use App\Support\Scheduling\RoomAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class CustomerCancelBooking
{
    public function __invoke(User $customer, Booking $booking, ActionContext $context): Booking
    {
        return (new BookingMutation)->run($booking->getKey(), function (Booking $locked) use ($customer, $context): Booking {
            if ((int) $locked->user_id !== (int) $customer->getKey()) {
                throw new AuthorizationException;
            }

            if (config('booking.online_payments_enabled') !== true) {
                throw ValidationException::withMessages([
                    'booking' => __('validation.booking.self_cancel_unavailable'),
                ]);
            }

            $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
            $cutoffHours = max(0, (int) config('booking.customer_self_cancel_cutoff_hours'));
            $unpaid = $locked->status === BookingStatus::AwaitingPayment
                && $locked->payment_preference === 'online';
            $paid = $locked->status === BookingStatus::Confirmed
                && $locked->payment_preference === 'online'
                && $locked->starts_at !== null
                && $now->lessThanOrEqualTo($locked->starts_at->subHours($cutoffHours));

            if (! $unpaid && ! $paid) {
                throw ValidationException::withMessages([
                    'booking' => __('validation.booking.self_cancel_unavailable'),
                ]);
            }

            $locked->refund_reason = 'cancelled_by_customer';
            if ($paid) {
                $locked->refund_eligible_at = $now;
            }

            if (Schema::hasTable('room_reservations')) {
                $reservation = RoomReservation::query()->where('booking_id', $locked->getKey())->lockForUpdate()->first();
                if ($reservation && $reservation->released_at === null && $now->lessThan($reservation->ends_at)) {
                    (new RoomAllocator)->releaseLocked($locked, 'cancelled_by_customer', $now);
                }
            }

            $this->closePaymentLocked($locked, $unpaid);

            return (new BookingStateWriter)->transitionLocked(
                $locked,
                BookingStatus::Cancelled,
                null,
                null,
                $context,
                null,
                'customer',
            );
        });
    }

    private function closePaymentLocked(Booking $booking, bool $unpaid): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        $payment = Payment::query()
            ->where('booking_id', $booking->getKey())
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $payment instanceof Payment) {
            return;
        }

        if ($unpaid && in_array($payment->state, [PaymentState::PendingIntent, PaymentState::AwaitingCustomer, PaymentState::Failed], true)) {
            $payment->forceFill(['state' => PaymentState::Cancelled])->save();

            app(OutboxWriter::class)->record('midtrans.expire', 'midtrans.expire:'.$payment->getKey(), [
                'booking_id' => $booking->getKey(),
                'payment_id' => $payment->getKey(),
            ]);

            return;
        }

        if (! $unpaid && in_array($payment->state, [PaymentState::Paid, PaymentState::LatePaidRefundNeeded], true)) {
            app(OutboxWriter::class)->record(
                'payment.refund.process',
                'payment.refund.process:'.$payment->getKey().':customer_cancel',
                [
                    'booking_id' => $booking->getKey(),
                    'payment_id' => $payment->getKey(),
                    'trigger' => 'customer_cancel',
                ],
            );
        }
    }
}
