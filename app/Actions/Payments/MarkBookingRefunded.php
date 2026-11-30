<?php

namespace App\Actions\Payments;

use App\Enums\RefundState;
use App\Models\Booking;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Policies\BookingPolicy;
use App\Support\Bookings\BookingMutation;
use App\Support\Outbox\OutboxWriter;
use App\Support\Staff\StaffAccessLock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff-confirmed completion of a refund that Midtrans could not process,
 * clearing the booking from the refund_due queue with an optional note.
 */
final class MarkBookingRefunded
{
    public function __invoke(User $actor, int $bookingId, ?string $note = null): PaymentRefund
    {
        return (new StaffAccessLock)->run(function () use ($actor, $bookingId, $note): PaymentRefund {
            if (! $actor->exists || ! $actor->getKey() || $actor->getConnection() !== DB::connection()) {
                throw new AuthorizationException;
            }
            $lockedActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            if (! $lockedActor || ! (new BookingPolicy)->updateStatus($lockedActor, new Booking)) {
                throw new AuthorizationException;
            }

            return (new BookingMutation)->run($bookingId, function (Booking $locked) use ($lockedActor, $note): PaymentRefund {
                $refund = PaymentRefund::query()
                    ->where('booking_id', $locked->getKey())
                    ->whereIn('state', [RefundState::RefundDue, RefundState::Failed])
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (! $refund instanceof PaymentRefund) {
                    throw ValidationException::withMessages([
                        'refund' => __('admin.status.refund_unavailable'),
                    ]);
                }

                $note = is_string($note) ? trim($note) : '';

                $refund->forceFill([
                    'state' => RefundState::Refunded,
                    'mode' => 'manual_fallback',
                    'staff_note' => $note === '' ? $refund->staff_note : mb_substr($note, 0, 500),
                    'actor_user_id' => $lockedActor->getKey(),
                    'refunded_at' => CarbonImmutable::now('UTC')->setMicrosecond(0),
                ])->save();

                app(OutboxWriter::class)->record('booking.refund_updated', 'booking.refund_updated:'.$refund->getKey(), [
                    'booking_id' => $locked->getKey(),
                    'refund_id' => $refund->getKey(),
                ]);

                return $refund;
            });
        });
    }
}
