<?php

namespace App\Actions;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Support\BookingQuoteResolver;
use App\Support\Bookings\BookingSchedule;
use App\Support\Outbox\BookingCreatedOutbox;
use App\Support\Outbox\OutboxWriter;
use App\Support\Scheduling\BookingSubmissionAvailability;
use App\Support\Scheduling\RoomAllocator;
use App\Support\Scheduling\ScheduleLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

class CreateBooking
{
    public function __construct(
        private readonly BookingQuoteResolver $quoteResolver,
        private readonly BookingSubmissionAvailability $availability,
        private readonly BookingCreatedOutbox $bookingOutbox,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws JsonException
     */
    public function __invoke(User $user, array $data): Booking
    {
        $fingerprint = $this->fingerprint($data);
        $online = ($data['payment_preference'] ?? 'at_spa') === 'online';
        $create = fn (): Booking => $this->create($user, $data, $fingerprint, $online);

        try {
            // Online checkout holds a room at once, so it must own the schedule guard before touching rooms.
            return $online ? (new ScheduleLock)->run($create) : DB::transaction($create);
        } catch (QueryException $exception) {
            if (! $this->isUniqueConstraint($exception)) {
                throw $exception;
            }

            $existing = $this->existingBooking($user, (string) $data['submission_key']);

            if (! $existing instanceof Booking) {
                throw $exception;
            }

            return $this->matchingBooking($existing, $fingerprint);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws JsonException
     */
    private function create(User $user, array $data, string $fingerprint, bool $online): Booking
    {
        $existing = $this->existingBooking($user, (string) $data['submission_key']);

        if ($existing instanceof Booking) {
            return $this->matchingBooking($existing, $fingerprint);
        }

        if ($online) {
            $this->assertOnlineCheckoutAllowed($user);
        }

        $this->availability->validate($data);

        $bookingAttributes = $this->quoteResolver->resolve($user, $data)->bookingAttributes();

        if ($bookingAttributes['total_price_idr'] !== $data['expected_total_price_idr']) {
            throw ValidationException::withMessages([
                'expected_total_price_idr' => __('validation.booking.price_changed'),
            ]);
        }

        $booking = (new Booking)->forceFill([
            'user_id' => $user->id,
            'reference' => $this->reference(),
            'submission_key' => (string) $data['submission_key'],
            'request_fingerprint' => $fingerprint,
            'status' => $online ? BookingStatus::AwaitingPayment : BookingStatus::Pending,
            ...$bookingAttributes,
            'payment_preference' => $online ? 'online' : 'at_spa',
            'source_channel' => 'website',
            'locale' => app()->getLocale(),   // SetLocale has set the visitor's site language (id|en)
        ]);
        $schedule = new BookingSchedule;
        $startsAt = $schedule->startsAt($booking);
        $booking->forceFill([
            'starts_at' => $startsAt,
            'treatment_ends_at' => $schedule->treatmentEndsAt($booking),
        ]);

        if ($online) {
            $booking->payment_deadline_at = $this->checkoutDeadline($startsAt);
        }

        $booking->save();

        if ($online) {
            // The room is held immediately; staff are not notified and pending requests stay
            // untouched until settlement confirms this booking.
            (new RoomAllocator)->allocateLocked($booking);
            (new Payment)->forceFill([
                'booking_id' => $booking->id,
                'provider' => 'midtrans',
                'provider_order_id' => $booking->reference.'-1',
                'amount_idr' => (int) $booking->total_price_idr,
                'currency' => 'IDR',
                'state' => PaymentState::PendingIntent,
                'expires_at' => $booking->payment_deadline_at,
            ])->save();

            return $booking;
        }

        if (config('services.telegram.booking_notifications_enabled')) {
            $this->bookingOutbox->record($booking);
        }

        // A short receipt for the customer; staff-entered bookings get none.
        if (config('booking.customer_notices_enabled') === true) {
            app(OutboxWriter::class)->record('booking.received', 'booking.received:'.$booking->id, ['booking_id' => $booking->id]);
        }

        return $booking;
    }

    private function assertOnlineCheckoutAllowed(User $user): void
    {
        $checkoutMinutes = config('booking.minimum_provider_checkout_minutes');

        if (config('booking.online_payments_enabled') !== true
            || config('booking.scheduling_enabled') !== true
            || ! is_int($checkoutMinutes) || $checkoutMinutes < 1) {
            throw ValidationException::withMessages([
                'payment_preference' => __('validation.booking.online_unavailable'),
            ]);
        }

        // One unpaid checkout per customer: serialize on the user row, then count.
        User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

        if (Booking::query()
            ->where('user_id', $user->getKey())
            ->where('status', BookingStatus::AwaitingPayment->value)
            ->exists()) {
            throw ValidationException::withMessages([
                'payment_preference' => __('validation.booking.unpaid_checkout_exists'),
            ]);
        }
    }

    private function checkoutDeadline(CarbonImmutable $startsAt): CarbonImmutable
    {
        $deadline = CarbonImmutable::now('UTC')->setMicrosecond(0)
            ->addMinutes((int) config('booking.minimum_provider_checkout_minutes'));

        return $deadline->greaterThan($startsAt) ? $startsAt : $deadline;
    }

    private function existingBooking(User $user, string $submissionKey): ?Booking
    {
        return Booking::query()
            ->where('user_id', $user->id)
            ->where('submission_key', $submissionKey)
            ->first();
    }

    private function matchingBooking(Booking $booking, string $fingerprint): Booking
    {
        if (hash_equals($booking->request_fingerprint, $fingerprint)) {
            return $booking;
        }

        throw ValidationException::withMessages([
            'submission_key' => __('validation.unique', ['attribute' => 'submission key']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws JsonException
     */
    public static function fingerprint(array $attributes): string
    {
        unset($attributes['submission_key'], $attributes['expected_total_price_idr']);
        // Direct callers may omit the preference while HTTP requests normalize it; both mean pay at spa.
        $attributes['payment_preference'] = ($attributes['payment_preference'] ?? 'at_spa') === 'online' ? 'online' : 'at_spa';

        return hash('sha256', json_encode(
            self::canonicalize($attributes),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function canonicalize(array $value): array
    {
        ksort($value);

        foreach ($value as $key => $nested) {
            if (is_array($nested)) {
                $value[$key] = self::canonicalize($nested);
            }
        }

        return $value;
    }

    public static function reference(): string
    {
        return 'SJ-'.Str::ulid()->toBase32();
    }

    private function isUniqueConstraint(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        return in_array($sqlState, ['23000', '23505'], true)
            || str_contains($exception->getMessage(), 'UNIQUE constraint failed');
    }
}
