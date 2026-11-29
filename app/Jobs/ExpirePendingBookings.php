<?php

namespace App\Jobs;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RoomReservation;
use App\Support\ActionContext;
use App\Support\Bookings\BookingMutation;
use App\Support\Bookings\BookingStateWriter;
use App\Support\Outbox\OutboxWriter;
use App\Support\Scheduling\RoomAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ExpirePendingBookings
{
    public function handle(): void
    {
        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
        $window = (int) config('booking.minimum_provider_checkout_minutes'); // null → 0

        // ponytail: 200 per minute, earliest due first; raise the limit if a backlog ever builds.
        $ids = Booking::query()
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::AwaitingPayment->value])
            ->whereNotNull('starts_at')
            ->where(function ($query) use ($now, $window): void {
                $query->where('starts_at', '<=', $now->addMinutes($window)->format('Y-m-d H:i:s'))
                    ->orWhere(function ($query) use ($now): void {
                        // An online checkout expires when its payment window closes, long before the visit.
                        $query->where('status', BookingStatus::AwaitingPayment->value)
                            ->whereNotNull('payment_deadline_at')
                            ->where('payment_deadline_at', '<=', $now->format('Y-m-d H:i:s'));
                    });
            })
            ->orderBy('starts_at')->orderBy('id')
            ->limit(200)
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $this->expireIfDue((int) $id, $now);
            } catch (Throwable $exception) {
                report($exception); // one bad row must not stop the others or every later run
            }
        }
    }

    /** Re-checks the locked row; returns whether it expired the booking. */
    public function expireIfDue(int $bookingId, CarbonImmutable $now): bool
    {
        $roomAware = Schema::hasTable('room_reservations');

        return (new BookingMutation)->run($bookingId, function (Booking $locked) use ($now, $roomAware): bool {
            if (! in_array($locked->status, [BookingStatus::Pending, BookingStatus::AwaitingPayment], true) || $locked->starts_at === null) {
                return false;
            }
            $checkout = $locked->status === BookingStatus::AwaitingPayment;
            $deadlineDue = $checkout
                && $locked->payment_deadline_at !== null
                && ! $now->lessThan($locked->payment_deadline_at);
            $window = $locked->status === BookingStatus::Pending && $locked->payment_preference === 'online'
                ? (int) config('booking.minimum_provider_checkout_minutes')
                : 0;
            if (! $deadlineDue && $now->lessThan($locked->starts_at->subMinutes($window))) {
                return false;
            }

            if ($roomAware) {
                $reservation = RoomReservation::query()->where('booking_id', $locked->getKey())->lockForUpdate()->first();
                if ($reservation && $reservation->released_at === null && $now->lessThan($reservation->ends_at)) {
                    (new RoomAllocator)->releaseLocked($locked, $checkout ? 'payment_expired' : 'booking_expired', $now);
                }
            }

            if ($checkout) {
                // Never paid, so there is nothing to refund; the reason only labels the cancel.
                $locked->refund_reason = 'payment_expired';
                $this->expirePaymentLocked($locked);
            } else {
                $locked->refund_eligible_at = $now;
                $locked->refund_reason = 'expired';
            }

            (new BookingStateWriter)->transitionLocked(
                $locked,
                BookingStatus::Cancelled,
                null,              // reason: the UI shows the System label instead
                null,              // actor: a trusted system worker
                new ActionContext('system'),
            );

            return true;
        });
    }

    private function expirePaymentLocked(Booking $booking): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        $payment = Payment::query()
            ->where('booking_id', $booking->getKey())
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $payment instanceof Payment
            || ! in_array($payment->state, [PaymentState::PendingIntent, PaymentState::AwaitingCustomer, PaymentState::Failed], true)) {
            return;
        }

        $payment->forceFill(['state' => PaymentState::Expired])->save();

        // Delivered later, outside every lock, so a slow Midtrans call never holds up expiry.
        app(OutboxWriter::class)->record('midtrans.expire', 'midtrans.expire:'.$payment->id, [
            'booking_id' => $booking->getKey(),
            'payment_id' => $payment->getKey(),
        ]);
    }
}
