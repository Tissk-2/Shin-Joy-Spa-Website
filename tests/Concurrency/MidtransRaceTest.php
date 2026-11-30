<?php

namespace Tests\Concurrency;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\BookingSettings;
use App\Models\OutboxMessage;
use App\Models\Payment;
use App\Models\Room;
use App\Models\RoomReservation;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceVariant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MidtransRaceTest extends ConcurrencyTestCase
{
    public function test_concurrent_online_checkouts_by_same_customer_allow_only_one_awaiting_payment_hold(): void
    {
        $user = $this->onlineCheckoutFixture();

        $this->worker('online_checkout', 'first', $user->id);
        $this->worker('online_checkout', 'second', $user->id);
        file_put_contents($this->directory.'/first-go', 'go');
        ConcurrencyDatabase::wait($this->directory.'/first-acquired', $this->workers['first']);
        file_put_contents($this->directory.'/second-go', 'go');
        ConcurrencyDatabase::wait($this->directory.'/second-attempting', $this->workers['second']);
        usleep(150000);
        $this->assertTrue($this->workers['second']->isRunning());
        $this->assertFileDoesNotExist($this->directory.'/second-acquired');
        file_put_contents($this->directory.'/release-first', 'release');

        $this->assertSame(0, $this->workers['first']->wait(), $this->workers['first']->getErrorOutput());
        $this->assertSame(0, $this->workers['second']->wait(), $this->workers['second']->getErrorOutput());
        $this->assertSame('awaiting_payment', $this->workers['first']->getOutput());
        $this->assertSame('online_limit', $this->workers['second']->getOutput());

        $this->assertSame(1, Booking::query()->count());
        $this->assertSame(BookingStatus::AwaitingPayment, Booking::query()->sole()->status);
        $this->assertSame(1, RoomReservation::query()->whereNull('released_at')->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(PaymentState::PendingIntent, Payment::query()->sole()->state);
    }

    public function test_expiry_winning_the_lock_before_settlement_keeps_booking_cancelled_and_queues_refund(): void
    {
        ['booking' => $booking, 'reservation' => $reservation, 'payment' => $payment] = $this->awaitingCheckoutFixture();

        $this->worker('expire_checkout', 'first', $booking->id);
        $this->worker('settle_webhook', 'second', $booking->id);
        file_put_contents($this->directory.'/first-go', 'go');
        ConcurrencyDatabase::wait($this->directory.'/first-acquired', $this->workers['first']);
        file_put_contents($this->directory.'/second-go', 'go');
        ConcurrencyDatabase::wait($this->directory.'/second-attempting', $this->workers['second']);
        usleep(150000);
        $this->assertTrue($this->workers['second']->isRunning());
        $this->assertFileDoesNotExist($this->directory.'/second-acquired');
        file_put_contents($this->directory.'/release-first', 'release');

        $this->assertSame(0, $this->workers['first']->wait(), $this->workers['first']->getErrorOutput());
        $this->assertSame(0, $this->workers['second']->wait(), $this->workers['second']->getErrorOutput());
        $this->assertSame('expired', $this->workers['first']->getOutput());
        $this->assertSame('late_payment_refund_due', $this->workers['second']->getOutput());

        $freshBooking = $booking->fresh();
        $this->assertSame(BookingStatus::Cancelled, $freshBooking->status);
        $this->assertSame('late_payment_after_expiry', $freshBooking->refund_reason);
        $this->assertNotNull($reservation->fresh()->released_at);
        $this->assertSame(PaymentState::LatePaidRefundNeeded, $payment->fresh()->state);
        $this->assertSame(1, OutboxMessage::query()->where('type', 'payment.refund.process')->count());
    }

    public function test_settlement_winning_the_lock_before_expiry_confirms_booking_and_skips_expiry(): void
    {
        ['booking' => $booking, 'reservation' => $reservation, 'payment' => $payment] = $this->awaitingCheckoutFixture();

        $this->worker('settle_webhook', 'first', $booking->id);
        $this->worker('expire_checkout', 'second', $booking->id);
        file_put_contents($this->directory.'/first-go', 'go');
        ConcurrencyDatabase::wait($this->directory.'/first-acquired', $this->workers['first']);
        file_put_contents($this->directory.'/second-go', 'go');
        ConcurrencyDatabase::wait($this->directory.'/second-attempting', $this->workers['second']);
        usleep(150000);
        $this->assertTrue($this->workers['second']->isRunning());
        $this->assertFileDoesNotExist($this->directory.'/second-acquired');
        file_put_contents($this->directory.'/release-first', 'release');

        $this->assertSame(0, $this->workers['first']->wait(), $this->workers['first']->getErrorOutput());
        $this->assertSame(0, $this->workers['second']->wait(), $this->workers['second']->getErrorOutput());
        $this->assertSame('confirmed', $this->workers['first']->getOutput());
        $this->assertSame('not_expired', $this->workers['second']->getOutput());

        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
        $this->assertNull($reservation->fresh()->released_at);
        $this->assertSame(PaymentState::Paid, $payment->fresh()->state);
        $this->assertSame(0, OutboxMessage::query()->where('type', 'payment.refund.process')->count());
        $this->assertSame(0, OutboxMessage::query()->where('type', 'midtrans.expire')->count());
    }

    private function onlineCheckoutFixture(): User
    {
        BookingSettings::create([
            'id' => 1,
            'version' => 1,
            'review_intervals' => [['weekday' => 7, 'start_minute' => 0, 'end_minute' => 60]],
            'review_target_minutes' => 30,
            'booking_horizon_days' => 7,
            'minimum_lead_minutes' => 0,
            'minimum_checkout_minutes' => 15,
        ]);
        $category = ServiceCategory::create([
            'slug' => 'local',
            'name_id' => 'Local',
            'name_en' => 'Local',
            'image_path' => '',
            'display_order' => 0,
            'is_active' => true,
            'published_at' => now(),
        ]);
        $service = Service::create([
            'category_id' => $category->id,
            'slug' => 'local',
            'name_id' => 'Local',
            'name_en' => 'Local',
            'description_id' => '',
            'description_en' => '',
            'long_description_id' => '',
            'long_description_en' => '',
            'duration_minutes' => 60,
            'price_idr' => 1,
            'image_path' => '',
            'gallery_paths' => [],
            'popularity' => 0,
            'display_order' => 0,
            'is_active' => true,
            'published_at' => now(),
        ]);
        $variant = ServiceVariant::create([
            'service_id' => $service->id,
            'code' => 'base',
            'treatment_mode' => 'regular',
            'duration_minutes' => 60,
            'price_idr' => 1,
            'display_order' => 0,
            'is_active' => true,
            'published_at' => now(),
        ]);
        $room = Room::create([
            'code' => 'room',
            'name' => 'Room',
            'type' => 'standard',
            'capacity' => 4,
            'is_active' => true,
            'cleaning_minutes' => 15,
        ]);
        $room->variants()->attach($variant);

        return User::factory()->create();
    }

    /**
     * @return array{booking: Booking, reservation: RoomReservation, payment: Payment}
     */
    private function awaitingCheckoutFixture(): array
    {
        BookingSettings::create([
            'id' => 1,
            'version' => 1,
            'review_intervals' => [['weekday' => 7, 'start_minute' => 0, 'end_minute' => 60]],
            'review_target_minutes' => 30,
            'booking_horizon_days' => 7,
            'minimum_lead_minutes' => 0,
            'minimum_checkout_minutes' => 15,
        ]);
        $room = Room::create([
            'code' => 'race-room',
            'name' => 'Race Room',
            'type' => 'standard',
            'capacity' => 4,
            'is_active' => true,
            'cleaning_minutes' => 15,
        ]);
        $booking = Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'base_price_idr' => 265000,
            'total_price_idr' => 265000,
            'appointment_date' => '2026-10-26',
            'appointment_time' => '10:30',
            'starts_at' => CarbonImmutable::parse('2026-10-26 03:30:00', 'UTC'),
            'treatment_ends_at' => CarbonImmutable::parse('2026-10-26 05:00:00', 'UTC'),
            'payment_deadline_at' => CarbonImmutable::parse('2026-10-24 00:15:00', 'UTC'),
        ]);
        $reservation = RoomReservation::create([
            'booking_id' => $booking->id,
            'room_id' => $room->id,
            'starts_at' => CarbonImmutable::parse('2026-10-26 03:30:00', 'UTC'),
            'treatment_ends_at' => CarbonImmutable::parse('2026-10-26 05:00:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2026-10-26 05:15:00', 'UTC'),
            'cleaning_minutes' => 15,
        ]);
        $orderId = $booking->reference.'-1';
        $payment = new Payment;
        $payment->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $orderId,
            'amount_idr' => 265000,
            'currency' => 'IDR',
            'state' => PaymentState::AwaitingCustomer,
            'expires_at' => $booking->payment_deadline_at,
        ])->save();

        $now = now();
        $payload = [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '265000.00',
            'currency' => 'IDR',
            'payment_type' => 'qris',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'transaction_id' => 'tx-race-settlement',
        ];
        DB::table('payment_webhook_events')->insert([
            'provider' => 'midtrans',
            'deduplication_hash' => hash('sha256', $orderId.'|200|settlement|tx-race-settlement|265000.00|accept|IDR'),
            'provider_order_id' => $orderId,
            'provider_transaction_id' => 'tx-race-settlement',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '265000.00',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'booking' => $booking,
            'reservation' => $reservation,
            'payment' => $payment,
        ];
    }
}
