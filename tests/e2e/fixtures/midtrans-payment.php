<?php

use App\Enums\TreatmentMode;
use App\Enums\UserRole;
use App\Jobs\ExpirePendingBookings;
use App\Models\Booking;
use App\Models\BookingSettings;
use App\Models\OutboxMessage;
use App\Models\Room;
use App\Models\RoomReservation;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceVariant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expected = realpath(base_path('storage/framework/testing.sqlite'));
$actual = realpath((string) config('database.connections.sqlite.database'));

if (
    ! app()->environment('testing')
    || config('database.default') !== 'sqlite'
    || ! $expected
    || $actual !== $expected
    || DB::connection()->getDriverName() !== 'sqlite'
    || realpath((string) DB::connection()->getDatabaseName()) !== $expected
    || config('booking.online_payments_enabled') !== true
    || config('booking.scheduling_enabled') !== true
    || config('services.telegram.booking_notifications_enabled') !== false
    || config('mail.default') !== 'array'
    || config('app.config_cache') === base_path('bootstrap/cache/config.php')
) {
    throw new RuntimeException('Unsafe Midtrans E2E fixture environment.');
}

Notification::fake();
Mail::fake();

$action = $argv[1] ?? '';

$inspectBooking = static function (string $reference): array {
    $booking = Booking::query()->where('reference', $reference)->sole();
    $reservation = Schema::hasTable('room_reservations')
        ? RoomReservation::query()->where('booking_id', $booking->id)->first()
        : null;

    $payment = null;
    $providerOrderIds = [];
    if (Schema::hasTable('payments')) {
        $providerOrderIds = DB::table('payments')
            ->where('booking_id', $booking->id)
            ->orderBy('id')
            ->pluck('provider_order_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        $paymentRow = DB::table('payments')
            ->where('booking_id', $booking->id)
            ->orderByDesc('id')
            ->first();

        if ($paymentRow !== null) {
            $payment = [
                'id' => (int) $paymentRow->id,
                'state' => (string) $paymentRow->state,
                'providerOrderId' => (string) $paymentRow->provider_order_id,
                'providerTransactionId' => $paymentRow->provider_transaction_id !== null
                    ? (string) $paymentRow->provider_transaction_id
                    : null,
                'paymentChannel' => $paymentRow->payment_channel !== null
                    ? (string) $paymentRow->payment_channel
                    : null,
                'snapToken' => $paymentRow->snap_token !== null
                    ? (string) $paymentRow->snap_token
                    : null,
                'checkoutUrl' => $paymentRow->checkout_url !== null
                    ? (string) $paymentRow->checkout_url
                    : null,
                'amountIdr' => (int) $paymentRow->amount_idr,
                'paidAt' => $paymentRow->paid_at !== null ? (string) $paymentRow->paid_at : null,
                'expiresAt' => $paymentRow->expires_at !== null ? (string) $paymentRow->expires_at : null,
            ];
        }
    }

    $webhookEvents = [];
    $webhookEventIds = [];
    if ($providerOrderIds !== [] && Schema::hasTable('payment_webhook_events')) {
        $webhookRows = DB::table('payment_webhook_events')
            ->whereIn('provider_order_id', $providerOrderIds)
            ->orderBy('id')
            ->get();

        foreach ($webhookRows as $row) {
            $webhookEventIds[] = (int) $row->id;
            $webhookEvents[] = [
                'id' => (int) $row->id,
                'providerOrderId' => (string) $row->provider_order_id,
                'providerTransactionId' => $row->provider_transaction_id !== null
                    ? (string) $row->provider_transaction_id
                    : null,
                'transactionStatus' => (string) $row->transaction_status,
                'outcome' => $row->outcome !== null ? (string) $row->outcome : null,
            ];
        }
    }

    $refunds = [];
    if (Schema::hasTable('payment_refunds')) {
        $refundRows = DB::table('payment_refunds')
            ->where('booking_id', $booking->id)
            ->orderBy('id')
            ->get();

        foreach ($refundRows as $row) {
            $refunds[] = [
                'id' => (int) $row->id,
                'trigger' => (string) $row->trigger,
                'mode' => (string) $row->mode,
                'state' => (string) $row->state,
                'amountIdr' => (int) $row->amount_idr,
                'providerRefundKey' => $row->provider_refund_key !== null
                    ? (string) $row->provider_refund_key
                    : null,
                'providerStatusMessage' => $row->provider_status_message !== null
                    ? (string) $row->provider_status_message
                    : null,
                'staffNote' => $row->staff_note !== null ? (string) $row->staff_note : null,
                'refundedAt' => $row->refunded_at !== null ? (string) $row->refunded_at : null,
            ];
        }
    }

    $outboxEvents = OutboxMessage::query()
        ->where(function ($query) use ($booking, $providerOrderIds, $webhookEventIds): void {
            $query->where('deduplication_key', 'like', '%:'.$booking->id)
                ->orWhere('deduplication_key', 'like', '%:'.$booking->id.':%')
                ->orWhere('payload', 'like', '%"booking_id":'.$booking->id.'%');

            foreach ($providerOrderIds as $orderId) {
                $query->orWhere('deduplication_key', 'like', '%'.$orderId.'%')
                    ->orWhere('payload', 'like', '%'.$orderId.'%');
            }

            foreach ($webhookEventIds as $eventId) {
                $query->orWhere('deduplication_key', 'like', '%:'.$eventId)
                    ->orWhere('deduplication_key', 'like', '%:'.$eventId.':%')
                    ->orWhere('payload', 'like', '%"payment_webhook_event_id":'.$eventId.'%')
                    ->orWhere('payload', 'like', '%"webhook_event_id":'.$eventId.'%');
            }
        })
        ->orderBy('id')
        ->get()
        ->map(static fn (OutboxMessage $message): array => [
            'id' => (int) $message->id,
            'type' => (string) $message->type,
            'deduplicationKey' => (string) $message->deduplication_key,
        ])
        ->values()
        ->all();

    return [
        'reference' => (string) $booking->reference,
        'status' => $booking->status->value,
        'paymentPreference' => $booking->payment_preference,
        'bookingVersion' => (int) $booking->booking_version,
        'startsAt' => $booking->starts_at?->toISOString(),
        'paymentDeadlineAt' => $booking->payment_deadline_at?->toISOString(),
        'refundReason' => $booking->refund_reason,
        'roomReservationReleasedAt' => $reservation?->released_at?->toISOString(),
        'roomReservationReleaseReason' => $reservation?->release_reason,
        'payment' => $payment,
        'refunds' => $refunds,
        'outboxEvents' => $outboxEvents,
        'webhookEvents' => $webhookEvents,
    ];
};

if ($action === 'seed') {
    $intervals = [];
    for ($weekday = 1; $weekday <= 7; $weekday++) {
        $intervals[] = ['weekday' => $weekday, 'start_minute' => 540, 'end_minute' => 1260];
    }

    $settings = BookingSettings::query()->find(1);
    if ($settings === null) {
        BookingSettings::create([
            'id' => 1,
            'version' => 1,
            'review_intervals' => $intervals,
            'review_target_minutes' => 30,
            'booking_horizon_days' => 30,
            'minimum_lead_minutes' => 0,
            'minimum_checkout_minutes' => 15,
        ]);
    } else {
        $settings->update([
            'review_intervals' => $intervals,
            'review_target_minutes' => 30,
            'booking_horizon_days' => 30,
            'minimum_lead_minutes' => 0,
            'minimum_checkout_minutes' => 15,
        ]);
    }

    $owner = User::query()->where('email', 'midtrans-owner@example.test')->first();
    if ($owner === null) {
        $owner = User::factory()->owner()->create([
            'name' => 'Midtrans E2E Owner',
            'email' => 'midtrans-owner@example.test',
            'password' => 'calmspa9',
            'can_manage_bookings' => true,
        ]);
    } else {
        $owner->forceFill([
            'role' => UserRole::Owner,
            'can_manage_bookings' => true,
            'email_verified_at' => $owner->email_verified_at ?? now(),
        ])->save();
    }

    $nezuko = Service::query()->where('slug', 'nezuko')->sole();
    $nezuko->forceFill([
        'pricing_basis' => 'per_booking',
        'min_guests' => 1,
        'max_guests' => 4,
        'pricing_verified_at' => now(),
        'pricing_verified_by' => $owner->id,
    ])->save();

    $nezukoVariants = ServiceVariant::query()->where('service_id', $nezuko->id)->get();
    foreach (['MID-A' => 'Midtrans Quiet Room', 'MID-B' => 'Midtrans Garden Room'] as $code => $name) {
        $room = Room::query()->firstOrCreate(
            ['code' => $code],
            [
                'name' => $name,
                'type' => 'Private',
                'capacity' => 2,
                'is_active' => true,
                'cleaning_minutes' => 15,
            ],
        );
        $room->variants()->syncWithoutDetaching($nezukoVariants->pluck('id')->all());
    }

    $category = ServiceCategory::query()->firstOrCreate(
        ['slug' => 'package'],
        [
            'name_id' => 'Paket Spa',
            'name_en' => 'Spa Packages',
            'image_path' => '/img/package.jpg',
            'display_order' => 1,
            'is_active' => true,
            'published_at' => now(),
        ],
    );

    $singleService = Service::query()->where('slug', 'midtrans-single-room')->first();
    if ($singleService === null) {
        $singleService = Service::create([
            'category_id' => $category->id,
            'slug' => 'midtrans-single-room',
            'name_id' => 'Terapi Ruang Tunggal',
            'name_en' => 'Single Room Therapy',
            'description_id' => 'Perawatan khusus satu ruang untuk uji ketersediaan.',
            'description_en' => 'Single-room treatment for availability contention.',
            'long_description_id' => 'Perawatan khusus satu ruang untuk uji ketersediaan.',
            'long_description_en' => 'Single-room treatment for availability contention.',
            'duration_minutes' => null,
            'price_idr' => null,
            'image_path' => '/img/massage.jpg',
            'gallery_paths' => ['/img/massage.jpg'],
            'popularity' => 50,
            'is_vip' => false,
            'display_order' => 50,
            'is_active' => true,
            'published_at' => now(),
            'pricing_basis' => 'per_booking',
            'min_guests' => 1,
            'max_guests' => 2,
            'pricing_verified_at' => now(),
            'pricing_verified_by' => $owner->id,
        ]);
    }

    $singleVariant = ServiceVariant::query()->firstOrCreate(
        ['code' => 'midtrans-single-regular-90'],
        [
            'service_id' => $singleService->id,
            'treatment_mode' => TreatmentMode::Regular,
            'duration_minutes' => 90,
            'price_idr' => 265000,
            'display_order' => 0,
            'is_active' => true,
            'published_at' => now(),
        ],
    );

    $singleRoom = Room::query()->firstOrCreate(
        ['code' => 'MID-SINGLE'],
        [
            'name' => 'Midtrans Single Suite',
            'type' => 'Private',
            'capacity' => 2,
            'is_active' => true,
            'cleaning_minutes' => 15,
        ],
    );
    $singleRoom->variants()->sync([$singleVariant->id]);

    echo json_encode([
        'database' => $actual,
        'ownerEmail' => 'midtrans-owner@example.test',
        'nezukoSlug' => 'nezuko',
        'singleRoomSlug' => 'midtrans-single-room',
    ]);
    exit(0);
}

if ($action === 'prime-snap') {
    $reference = $argv[2] ?? '';
    if ($reference === '') {
        throw new InvalidArgumentException('Expected booking reference.');
    }

    $booking = Booking::query()->where('reference', $reference)->sole();
    $primed = false;

    if (Schema::hasTable('payments')) {
        $payment = DB::table('payments')
            ->where('booking_id', $booking->id)
            ->orderByDesc('id')
            ->first();

        if ($payment !== null && $payment->state === 'pending_intent' && $payment->snap_token === null) {
            DB::table('payments')
                ->where('id', $payment->id)
                ->update([
                    'state' => 'awaiting_customer',
                    'snap_token' => 'e2e-snap-token-'.$booking->reference,
                    'checkout_url' => 'https://app.sandbox.midtrans.com/snap/vtweb/'.$booking->reference,
                    'expires_at' => $booking->payment_deadline_at?->utc()->format('Y-m-d H:i:s'),
                    'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                ]);
            $primed = true;
        }
    }

    echo json_encode([
        ...$inspectBooking($reference),
        'primed' => $primed,
    ]);
    exit(0);
}

if ($action === 'expire') {
    $reference = $argv[2] ?? '';
    if ($reference === '') {
        throw new InvalidArgumentException('Expected booking reference.');
    }

    $booking = Booking::query()->where('reference', $reference)->sole();
    $expiredAt = CarbonImmutable::now('UTC')->subMinute()->setMicrosecond(0)->format('Y-m-d H:i:s');

    DB::table('bookings')
        ->where('id', $booking->id)
        ->update(['payment_deadline_at' => $expiredAt]);

    if (Schema::hasTable('payments')) {
        DB::table('payments')
            ->where('booking_id', $booking->id)
            ->update(['expires_at' => $expiredAt]);
    }

    app(ExpirePendingBookings::class)->handle();

    echo json_encode($inspectBooking($reference));
    exit(0);
}

if ($action === 'set-start') {
    $reference = $argv[2] ?? '';
    $hoursArg = $argv[3] ?? '';
    if ($reference === '' || ! is_numeric($hoursArg)) {
        throw new InvalidArgumentException('Expected booking reference and numeric hours ahead.');
    }

    $booking = Booking::query()->where('reference', $reference)->sole();
    $hoursAhead = (float) $hoursArg;
    $startsAtUtc = CarbonImmutable::now('UTC')
        ->addSeconds((int) round($hoursAhead * 3600))
        ->setMicrosecond(0);
    $durationMinutes = max(15, (int) $booking->total_duration_minutes);
    $treatmentEndsAtUtc = $startsAtUtc->addMinutes($durationMinutes);
    $jakartaStart = $startsAtUtc->setTimezone('Asia/Jakarta');

    DB::table('bookings')
        ->where('id', $booking->id)
        ->update([
            'starts_at' => $startsAtUtc->format('Y-m-d H:i:s'),
            'treatment_ends_at' => $treatmentEndsAtUtc->format('Y-m-d H:i:s'),
            'appointment_date' => $jakartaStart->format('Y-m-d'),
            'appointment_time' => $jakartaStart->format('H:i'),
            'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
        ]);

    if (Schema::hasTable('room_reservations')) {
        $reservation = RoomReservation::query()->where('booking_id', $booking->id)->first();
        if ($reservation !== null) {
            $endsAtUtc = $treatmentEndsAtUtc->addMinutes((int) $reservation->cleaning_minutes);
            DB::table('room_reservations')
                ->where('id', $reservation->id)
                ->update([
                    'starts_at' => $startsAtUtc->format('Y-m-d H:i:s'),
                    'treatment_ends_at' => $treatmentEndsAtUtc->format('Y-m-d H:i:s'),
                    'ends_at' => $endsAtUtc->format('Y-m-d H:i:s'),
                    'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                ]);
        }
    }

    echo json_encode($inspectBooking($reference));
    exit(0);
}

if ($action === 'mark-refund-due') {
    $reference = $argv[2] ?? '';
    if ($reference === '') {
        throw new InvalidArgumentException('Expected booking reference.');
    }

    $booking = Booking::query()->where('reference', $reference)->sole();
    if (! Schema::hasTable('payments') || ! Schema::hasTable('payment_refunds')) {
        throw new RuntimeException('Payments and payment_refunds tables are required.');
    }

    $payment = DB::table('payments')
        ->where('booking_id', $booking->id)
        ->orderByDesc('id')
        ->first();

    if ($payment === null) {
        throw new RuntimeException("No payment row exists for booking {$reference}.");
    }

    $nowUtc = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    $refund = DB::table('payment_refunds')
        ->where('booking_id', $booking->id)
        ->orderByDesc('id')
        ->first();

    if ($refund !== null) {
        DB::table('payment_refunds')
            ->where('id', $refund->id)
            ->update([
                'mode' => 'manual_fallback',
                'state' => 'refund_due',
                'provider_status_message' => 'QRIS acquirer requires manual refund',
                'updated_at' => $nowUtc,
            ]);
    } else {
        DB::table('payment_refunds')->insert([
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
            'idempotency_key' => 'refund:'.$payment->id.':customer_cancel',
            'trigger' => 'customer_cancel',
            'amount_idr' => $booking->total_price_idr,
            'mode' => 'manual_fallback',
            'state' => 'refund_due',
            'provider_refund_key' => null,
            'provider_status_message' => 'QRIS acquirer requires manual refund',
            'actor_user_id' => null,
            'staff_note' => null,
            'refunded_at' => null,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
    }

    echo json_encode($inspectBooking($reference));
    exit(0);
}

if ($action === 'inspect') {
    $reference = $argv[2] ?? '';
    if ($reference === '') {
        throw new InvalidArgumentException('Expected booking reference.');
    }

    echo json_encode($inspectBooking($reference));
    exit(0);
}

throw new InvalidArgumentException("Unsupported Midtrans fixture action: {$action}");
