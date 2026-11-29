<?php

namespace App\Actions;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RoomReservation;
use App\Models\User;
use App\Policies\BookingPolicy;
use App\Support\ActionContext;
use App\Support\Bookings\BookingMutation;
use App\Support\Bookings\BookingStateWriter;
use App\Support\Outbox\OutboxWriter;
use App\Support\Scheduling\RoomAllocator;
use App\Support\Staff\StaffAccessLock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CancelBooking
{
    public function __invoke(
        User $actor,
        int $bookingId,
        BookingStatus $expected,
        ?string $reason,
        ActionContext $context,
        ?int $expectedVersion = null,
    ): Booking {
        return (new StaffAccessLock)->run(function () use ($actor, $bookingId, $expected, $reason, $context, $expectedVersion): Booking {
            if (! $actor->exists || ! $actor->getKey() || $actor->getConnection() !== DB::connection()) {
                throw new AuthorizationException;
            }
            $lockedActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            // The policy deliberately ignores the booking argument; the locked
            // booking is reloaded later under the schedule guard.
            if (! $lockedActor || ! (new BookingPolicy)->cancel($lockedActor, (new Booking)->forceFill(['id' => $bookingId]))) {
                throw new AuthorizationException;
            }
            $roomAware = Schema::hasTable('room_reservations');
            if (config('booking.scheduling_enabled') && (! $roomAware || ! Schema::hasColumn('booking_status_changes', 'operational_confirmed_at'))) {
                throw ValidationException::withMessages(['room' => __('admin.status.room_unavailable')]);
            }

            return (new BookingMutation)->run($bookingId, function (Booking $locked) use ($lockedActor, $expected, $reason, $context, $roomAware, $expectedVersion): Booking {
                // Telegram buttons carry the version they were rendered for; a newer version is stale even in the same status.
                if ($locked->status !== $expected || ($expectedVersion !== null && $locked->booking_version !== $expectedVersion)) {
                    throw ValidationException::withMessages(['currentStatus' => __('admin.status.stale')]);
                }

                $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
                $locked->refund_eligible_at = $now;
                $locked->refund_reason = 'cancelled_by_staff';

                if ($roomAware) {
                    $reservation = RoomReservation::query()->where('booking_id', $locked->getKey())->lockForUpdate()->first();
                    if ($reservation && $reservation->released_at === null && $now->lessThan($reservation->ends_at)) {
                        (new RoomAllocator)->releaseLocked($locked, 'booking_cancelled', $now);
                    }
                }

                $this->queueRefundLocked($locked);

                return (new BookingStateWriter)->transitionLocked(
                    $locked,
                    BookingStatus::Cancelled,
                    $reason,
                    $lockedActor,
                    $context,
                );
            });
        });
    }

    private function queueRefundLocked(Booking $booking): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        $payment = Payment::query()
            ->where('booking_id', $booking->getKey())
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $payment instanceof Payment || ! in_array($payment->state, [PaymentState::Paid, PaymentState::LatePaidRefundNeeded], true)) {
            return;
        }

        app(OutboxWriter::class)->record(
            'payment.refund.process',
            'payment.refund.process:'.$payment->getKey().':staff_cancel',
            [
                'booking_id' => $booking->getKey(),
                'payment_id' => $payment->getKey(),
                'trigger' => 'staff_cancel',
            ],
        );
    }
}
