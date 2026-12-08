<?php

namespace App\Actions;

use App\Models\BookingServiceStatus;
use App\Models\User;
use App\Policies\BookingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class UpdateBookingServiceStatus
{
    /**
     * @return array{status: BookingServiceStatus, wasPaused: bool}
     */
    public function __invoke(User $actor, bool $isPaused, ?string $reason = null): array
    {
        return DB::transaction(function () use ($actor, $isPaused, $reason): array {
            if (! (new BookingPolicy)->toggleOnlineBooking($actor)) {
                throw new AuthorizationException;
            }

            $current = BookingServiceStatus::query()
                ->whereKey(BookingServiceStatus::SINGLETON_ID)
                ->lockForUpdate()
                ->first();

            $wasPaused = $current?->is_paused === true;
            $status = $current ?? new BookingServiceStatus(['id' => BookingServiceStatus::SINGLETON_ID]);

            $normalizedReason = is_string($reason) ? trim($reason) : null;
            if ($normalizedReason === '') {
                $normalizedReason = null;
            }

            if ($isPaused) {
                $status->fill([
                    'is_paused' => true,
                    'reason' => $normalizedReason,
                    'paused_at' => $wasPaused && $status->paused_at !== null
                        ? $status->paused_at
                        : CarbonImmutable::now('UTC'),
                    'updated_by_user_id' => $actor->getKey(),
                ]);
            } else {
                $status->fill([
                    'is_paused' => false,
                    'reason' => null,
                    'paused_at' => null,
                    'updated_by_user_id' => $actor->getKey(),
                ]);
            }

            $status->save();

            return [
                'status' => $status,
                'wasPaused' => $wasPaused,
            ];
        });
    }
}
