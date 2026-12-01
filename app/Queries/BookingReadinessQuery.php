<?php

namespace App\Queries;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\BookingSettings;
use App\Models\User;
use App\Support\Rooms\RoomBlockInterval;
use App\Support\Rooms\RoomInput;
use App\Support\Rooms\RoomWriteSchema;
use App\Support\Scheduling\BookingAvailabilitySchema;
use App\Support\Scheduling\BookingAvailabilityUnavailable;
use App\Support\Scheduling\BookingSettingsInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BookingReadinessQuery
{
    /** @return list<string> */
    public function issues(CarbonImmutable $now): array
    {
        try {
            (new BookingAvailabilitySchema)->requireReadable();
        } catch (BookingAvailabilityUnavailable) {
            return ['[schema] Room scheduling tables are missing or incomplete. Run the pending migrations first.'];
        }
        if (! (new RoomWriteSchema)->ready(singletons: true)) {
            return ['[schema] Scheduling write tables, operational confirmation columns, or lock guard rows are missing or incomplete. Run the pending migrations and verify schedule_guards/staff_access_guards id=1.'];
        }

        $audit = new RoomAssignmentAudit;
        $issues = [];

        if (User::query()->where('role', UserRole::Owner->value)->whereNotNull('email_verified_at')->doesntExist()) {
            $issues[] = '[staff] No verified owner account exists. Promote an owner with php artisan owner:grant <email> and verify their email.';
        }

        $settings = BookingSettings::query()->find(1);
        if ($settings === null) {
            $issues[] = '[settings] Booking settings have not been saved. The owner saves them at /admin/settings/booking.';
        } else {
            try {
                (new BookingSettingsInput)->persisted($settings);
            } catch (ValidationException) {
                $issues[] = '[settings] Saved booking settings are invalid. The owner re-saves them at /admin/settings/booking.';
            }
        }

        $services = (new PublicCatalogQuery)->categories()->flatMap->services->values();
        if ($services->isEmpty()) {
            $issues[] = '[pricing] No package is published.';
        }
        foreach ($services as $service) {
            if (! $service->hasVerifiedPricing()) {
                $issues[] = "[pricing] Package {$service->slug} has no verified pricing.";
            }
        }

        $activeRooms = DB::table('rooms')
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id')
            ->get(['id', 'code', 'capacity', 'cleaning_minutes']);
        if ($activeRooms->isEmpty()) {
            $issues[] = '[rooms] No room is active.';
        }
        $maxCleaning = 0;
        foreach ($activeRooms as $room) {
            if (! RoomInput::integer($room->capacity, 1, 4294967295)) {
                $issues[] = "[rooms] Active room {$room->code} has an invalid capacity ({$room->capacity}).";
            }
            if (! RoomInput::integer($room->cleaning_minutes, 0, 720)) {
                $issues[] = "[rooms] Active room {$room->code} has an invalid cleaning time ({$room->cleaning_minutes} minutes; allowed 0–720).";
            } else {
                $maxCleaning = max($maxCleaning, (int) $room->cleaning_minutes);
            }
        }
        $byVariant = DB::table('room_service_variant')->join('rooms', 'rooms.id', '=', 'room_service_variant.room_id')
            ->where('rooms.is_active', true)->get(['room_service_variant.service_variant_id', 'rooms.capacity'])
            ->groupBy('service_variant_id');
        foreach ($services as $service) {
            foreach ($service->variants as $variant) {
                $capacities = $byVariant->get($variant->id, collect())->pluck('capacity')->map(fn ($c) => (int) $c)->all();
                if ($capacities === []) {
                    $issues[] = "[rooms] Variant {$variant->code} of package {$service->slug} has no active compatible room.";
                } elseif ($service->hasVerifiedPricing() && max($capacities) < $service->max_guests) {
                    // Customers may pick any group up to the attested maximum; the whole group shares one room.
                    $issues[] = "[rooms] Variant {$variant->code} of package {$service->slug} has no active compatible room for {$service->max_guests} guests.";
                }
            }
        }

        $today = $now->setTimezone('Asia/Jakarta')->toDateString();

        $noStart = Booking::query()
            ->whereIn('status', ['pending', 'awaiting_payment', 'confirmed'])
            ->whereNull('starts_at')
            ->whereDate('appointment_date', '>=', $today)
            ->orderBy('appointment_date')
            ->orderBy('appointment_time')
            ->orderBy('id')
            ->get();
        foreach ($noStart as $booking) {
            $issues[] = "[assignments] Booking {$booking->reference} on {$booking->appointment_date->format('Y-m-d')} {$booking->appointment_time} WIB has no valid start time.";
        }

        foreach ($audit->unassigned($now) as $booking) {
            $issues[] = "[assignments] Booking {$booking->reference} on {$booking->appointment_date->format('Y-m-d')} {$booking->appointment_time} WIB is ".str_replace('_', ' ', $booking->status->value).' but holds no room.';
        }

        $interval = new RoomBlockInterval;
        foreach ($audit->unassignedCleaningTail($now, $maxCleaning) as $booking) {
            $freeAt = $interval->instant($booking, 'treatment_ends_at')->addMinutes($maxCleaning)->setTimezone('Asia/Jakarta')->format('Y-m-d H:i');
            $issues[] = "[assignments] Booking {$booking->reference} on {$booking->appointment_date->format('Y-m-d')} {$booking->appointment_time} WIB holds no room and blocks overlapping approvals until {$freeAt} WIB (cleaning window).";
        }

        array_push($issues, ...$audit->pendingIssues($now));
        array_push($issues, ...$audit->conflicts($now));

        return $issues;
    }
}
