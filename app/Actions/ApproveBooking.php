<?php

namespace App\Actions;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Policies\BookingPolicy;
use App\Support\ActionContext;
use App\Support\Bookings\BookingMutation;
use App\Support\Bookings\BookingSchedule;
use App\Support\Bookings\BookingStateWriter;
use App\Support\Scheduling\AutoDeclineUnfillablePending;
use App\Support\Scheduling\RoomAllocator;
use App\Support\Staff\StaffAccessLock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ApproveBooking
{
    public function __invoke(
        User $actor,
        int $bookingId,
        BookingStatus $expected,
        ActionContext $context,
        bool $operationalConfirmed = false,
        ?string $reason = null,
        ?int $expectedVersion = null,
    ): Booking {
        return (new StaffAccessLock)->run(function () use ($actor, $bookingId, $expected, $context, $operationalConfirmed, $reason, $expectedVersion): Booking {
            if (! $actor->exists || ! $actor->getKey() || $actor->getConnection() !== DB::connection()) {
                throw new AuthorizationException;
            }
            $lockedActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            // The policy deliberately ignores the booking argument; the locked
            // booking is reloaded later under the schedule guard.
            if (! $lockedActor || ! (new BookingPolicy)->approve($lockedActor, (new Booking)->forceFill(['id' => $bookingId]))) {
                throw new AuthorizationException;
            }
            $roomAware = Schema::hasTable('room_reservations');
            if (config('booking.scheduling_enabled') && (! $roomAware || ! Schema::hasColumn('booking_status_changes', 'operational_confirmed_at'))) {
                throw ValidationException::withMessages(['room' => __('admin.status.room_unavailable')]);
            }

            return (new BookingMutation)->run($bookingId, function (Booking $locked) use ($lockedActor, $expected, $context, $operationalConfirmed, $reason, $expectedVersion): Booking {
                // Telegram buttons carry the version they were rendered for; a newer version is stale even in the same status.
                if ($locked->status !== $expected || ($expectedVersion !== null && $locked->booking_version !== $expectedVersion)) {
                    throw ValidationException::withMessages(['currentStatus' => __('admin.status.stale')]);
                }

                $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
                if ($now->greaterThanOrEqualTo((new BookingSchedule)->startsAt($locked))) {
                    throw ValidationException::withMessages(['nextStatus' => __('admin.status.expired')]);
                }

                $confirmingPayment = $expected === BookingStatus::AwaitingPayment;
                $online = $locked->payment_preference === 'online';
                if (! $confirmingPayment && $online && ! config('booking.online_payments_enabled')) {
                    throw ValidationException::withMessages(['nextStatus' => __('admin.status.online_payments_disabled')]);
                }

                $attestedAt = null;
                $reservation = null;
                if (config('booking.scheduling_enabled') && ! $confirmingPayment) {
                    if (! $operationalConfirmed) {
                        throw ValidationException::withMessages(['operationalConfirmed' => __('admin.status.operational_required')]);
                    }
                    $allocator = new RoomAllocator;
                    try {
                        $reservation = $allocator->allocateLocked($locked);
                    } catch (ValidationException $error) {
                        if (RoomAllocator::isCatalogError($error)) {
                            throw ValidationException::withMessages(['catalog' => __('admin.status.catalog_unavailable')]);
                        }

                        throw ValidationException::withMessages(['room' => __('admin.status.room_unavailable')]);
                    }
                    // Bookings confirmed while scheduling was off hold no room; until
                    // bookings:reconcile-rooms assigns them, any room might be theirs.
                    // Refusing here rolls the new reservation back with the approval.
                    if ($allocator->hasUnassignedOverlapLocked($reservation)) {
                        throw ValidationException::withMessages(['room' => __('admin.status.unassigned_overlap')]);
                    }
                    $attestedAt = CarbonImmutable::now('UTC')->setMicrosecond(0);
                }

                $locked->approved_at ??= CarbonImmutable::now('UTC')->setMicrosecond(0);

                $nextStatus = $confirmingPayment || ! $online
                    ? BookingStatus::Confirmed
                    : BookingStatus::AwaitingPayment;

                $approved = (new BookingStateWriter)->transitionLocked(
                    $locked,
                    $nextStatus,
                    $reason,
                    $lockedActor,
                    $context,
                    $attestedAt,
                );

                if ($reservation !== null) {
                    (new AutoDeclineUnfillablePending)->declineLocked(
                        CarbonImmutable::instance($reservation->starts_at)->utc(),
                        CarbonImmutable::instance($reservation->ends_at)->utc(),
                        $locked->getKey(),
                    );
                }

                return $approved;
            });
        });
    }
}
