<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\Booking;
use App\Models\BookingSettings;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Room;
use App\Models\RoomReservation;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceVariant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class OnlineCheckoutFlowTest extends TestCase
{
    // Not RefreshDatabase: MidtransPaymentRecorder refuses to run inside an open transaction.
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[Kernel::class]->setArtisan(null);

        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-26 01:00:00', 'UTC'));

        config([
            'booking.scheduling_enabled' => true,
            'booking.online_payments_enabled' => true,
            'booking.minimum_provider_checkout_minutes' => 15,
            'booking.customer_self_cancel_cutoff_hours' => 6,
            'booking.customer_notices_enabled' => true,
            'services.telegram.booking_notifications_enabled' => true,
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => 'SB-Mid-server-online-flow-test',
            'services.midtrans.enabled_payments' => ['other_qris'],
        ]);

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_online_submission_holds_a_room_without_notifying_anyone(): void
    {
        $user = $this->fixture();

        $response = $this->actingAs($user)->post('/bookings', $this->payload());

        $booking = Booking::query()->sole();
        $response->assertStatus(303)->assertRedirect('/bookings/'.$booking->reference);
        $this->assertSame(BookingStatus::AwaitingPayment, $booking->status);
        $this->assertSame('online', $booking->payment_preference);
        $this->assertSame('2026-10-26 01:15:00', $booking->getRawOriginal('payment_deadline_at'));

        $payment = Payment::query()->sole();
        $this->assertSame(PaymentState::PendingIntent, $payment->state);
        $this->assertSame($booking->reference.'-1', $payment->provider_order_id);
        $this->assertSame((int) $booking->total_price_idr, (int) $payment->amount_idr);
        $this->assertSame('2026-10-26 01:15:00', $payment->getRawOriginal('expires_at'));

        $hold = RoomReservation::query()->where('booking_id', $booking->id)->sole();
        $this->assertNull($hold->released_at);
        $this->assertSame('2026-10-26 03:15:00', $hold->getRawOriginal('ends_at'));

        // No booking.created / booking.received: unpaid checkouts stay quiet.
        $this->assertDatabaseCount('outbox_messages', 0);
    }

    public function test_only_one_unpaid_checkout_is_allowed_per_customer(): void
    {
        $user = $this->fixture();

        $this->actingAs($user)->post('/bookings', $this->payload())->assertStatus(303);
        $this->actingAs($user)
            ->post('/bookings', $this->payload(['time' => '10:00']))
            ->assertSessionHasErrors([
                'payment_preference' => __('validation.booking.unpaid_checkout_exists'),
            ]);

        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_online_option_requires_the_payments_and_scheduling_switches(): void
    {
        $user = $this->fixture();

        config(['booking.online_payments_enabled' => false]);
        $this->actingAs($user)
            ->post('/bookings', $this->payload())
            ->assertSessionHasErrors([
                'payment_preference' => __('validation.booking.online_unavailable'),
            ]);

        config(['booking.online_payments_enabled' => true, 'booking.scheduling_enabled' => false]);
        $this->actingAs($user)
            ->post('/bookings', $this->payload())
            ->assertSessionHasErrors([
                'payment_preference' => __('validation.booking.online_unavailable'),
            ]);

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_retry_endpoint_creates_and_returns_a_snap_token(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-online-flow',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-online-flow',
            ], 201),
        ]);

        $user = User::factory()->create();
        $booking = $this->onlineBooking(['user_id' => $user->id]);
        $payment = $this->paymentFor($booking, PaymentState::PendingIntent);

        $response = $this->actingAs($user)
            ->postJson('/bookings/'.$booking->reference.'/payment/retry');

        $response->assertOk()
            ->assertJsonPath('snapToken', 'snap-token-online-flow')
            ->assertJsonPath('checkoutUrl', 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-online-flow')
            ->assertJsonPath('expiresAt', $booking->payment_deadline_at?->toIso8601String());

        $fresh = $payment->fresh();
        $this->assertSame(PaymentState::AwaitingCustomer, $fresh->state);
        $this->assertSame('snap-token-online-flow', $fresh->snap_token);

        Http::assertSent(function (Request $request) use ($booking): bool {
            return $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
                && $request['transaction_details']['order_id'] === $booking->reference.'-1';
        });
    }

    public function test_customer_cancels_an_unpaid_checkout_and_the_gateway_expire_is_queued(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/expire' => Http::response([
                'status_code' => '407',
                'status_message' => 'Success, transaction is expired',
            ]),
        ]);

        $user = $this->fixture();
        $booking = $this->onlineBooking(['user_id' => $user->id]);
        $payment = $this->paymentFor($booking, PaymentState::PendingIntent);
        $hold = $this->holdFor($booking);

        $this->actingAs($user)
            ->post('/bookings/'.$booking->reference.'/cancel')
            ->assertStatus(303)
            ->assertRedirect('/bookings/'.$booking->reference);

        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::Cancelled, $fresh->status);
        $this->assertSame('cancelled_by_customer', $fresh->refund_reason);
        $this->assertSame(PaymentState::Cancelled, $payment->fresh()->state);
        $this->assertNotNull($hold->fresh()->released_at);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'midtrans.expire',
            'deduplication_key' => 'midtrans.expire:'.$payment->id,
        ]);

        // Cancelling the local payment first must not stop the provider-side expiry.
        $this->artisan('outbox:dispatch')->assertExitCode(0);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.sandbox.midtrans.com/v2/'.rawurlencode($payment->provider_order_id).'/expire');
        $this->assertDatabaseHas('outbox_deliveries', [
            'handler_key' => 'midtrans',
            'state' => 'completed',
        ]);
    }

    public function test_customer_cancels_a_paid_booking_before_the_cutoff_and_queues_a_refund(): void
    {
        $user = $this->fixture();
        $booking = $this->onlineBooking([
            'user_id' => $user->id,
            'status' => BookingStatus::Confirmed,
            'appointment_date' => '2026-10-26',
            'appointment_time' => '14:00',
            'starts_at' => CarbonImmutable::parse('2026-10-26 13:00:00', 'UTC'),
            'treatment_ends_at' => CarbonImmutable::parse('2026-10-26 14:30:00', 'UTC'),
        ]);
        $payment = $this->paymentFor($booking, PaymentState::Paid, [
            'paid_at' => CarbonImmutable::now('UTC'),
            'payment_channel' => 'qris',
        ]);

        $this->actingAs($user)
            ->post('/bookings/'.$booking->reference.'/cancel')
            ->assertStatus(303);

        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::Cancelled, $fresh->status);
        $this->assertNotNull($fresh->refund_eligible_at);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'payment.refund.process',
            'deduplication_key' => 'payment.refund.process:'.$payment->id.':customer_cancel',
        ]);
    }

    public function test_customer_self_cancel_rejects_within_cutoff_and_pay_at_spa(): void
    {
        $user = $this->fixture();
        $late = $this->onlineBooking([
            'user_id' => $user->id,
            'status' => BookingStatus::Confirmed,
            'appointment_date' => '2026-10-26',
            'appointment_time' => '11:00',
            'starts_at' => CarbonImmutable::parse('2026-10-26 04:00:00', 'UTC'),
            'treatment_ends_at' => CarbonImmutable::parse('2026-10-26 05:30:00', 'UTC'),
        ]);
        $this->paymentFor($late, PaymentState::Paid, ['paid_at' => CarbonImmutable::now('UTC')]);

        $this->actingAs($user)
            ->post('/bookings/'.$late->reference.'/cancel')
            ->assertSessionHasErrors([
                'booking' => __('validation.booking.self_cancel_unavailable'),
            ]);
        $this->assertSame(BookingStatus::Confirmed, $late->fresh()->status);

        $atSpa = $this->onlineBooking([
            'user_id' => $user->id,
            'status' => BookingStatus::Confirmed,
            'payment_preference' => 'at_spa',
            'appointment_date' => '2026-10-28',
            'appointment_time' => '10:00',
        ]);

        $this->actingAs($user)
            ->post('/bookings/'.$atSpa->reference.'/cancel')
            ->assertSessionHasErrors([
                'booking' => __('validation.booking.self_cancel_unavailable'),
            ]);
        $this->assertSame(BookingStatus::Confirmed, $atSpa->fresh()->status);

        // When online payments are turned off, direct POST cancel is refused even for an existing online booking.
        config(['booking.online_payments_enabled' => false]);
        $online = $this->onlineBooking([
            'user_id' => $user->id,
            'status' => BookingStatus::AwaitingPayment,
            'appointment_date' => '2026-10-28',
            'appointment_time' => '11:00',
        ]);

        $this->actingAs($user)
            ->post('/bookings/'.$online->reference.'/cancel')
            ->assertSessionHasErrors([
                'booking' => __('validation.booking.self_cancel_unavailable'),
            ]);
        $this->assertSame(BookingStatus::AwaitingPayment, $online->fresh()->status);
    }

    public function test_other_customers_cannot_cancel_a_checkout(): void
    {
        $owner = User::factory()->create();
        $booking = $this->onlineBooking(['user_id' => $owner->id]);
        $this->paymentFor($booking, PaymentState::PendingIntent);

        $this->actingAs(User::factory()->create())
            ->post('/bookings/'.$booking->reference.'/cancel')
            ->assertNotFound();

        $this->assertSame(BookingStatus::AwaitingPayment, $booking->fresh()->status);
    }

    public function test_staff_marks_a_manual_refund_and_the_customer_is_notified(): void
    {
        $user = User::factory()->create();
        $staff = User::factory()->bookingStaff()->create();
        $booking = $this->onlineBooking([
            'user_id' => $user->id,
            'status' => BookingStatus::Cancelled,
            'refund_reason' => 'late_payment_after_expiry',
        ]);
        $payment = $this->paymentFor($booking, PaymentState::LatePaidRefundNeeded);
        $refund = (new PaymentRefund)->forceFill([
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
            'idempotency_key' => 'refund:'.$payment->id.':late_payment_after_expiry',
            'trigger' => 'late_payment_after_expiry',
            'amount_idr' => $payment->amount_idr,
            'mode' => 'manual_fallback',
            'state' => RefundState::RefundDue,
        ]);
        $refund->save();

        $this->actingAs($staff)
            ->patch('/admin/bookings/'.$booking->reference.'/refund', ['note' => 'Manual bank transfer done'])
            ->assertStatus(303);

        $fresh = $refund->fresh();
        $this->assertSame(RefundState::Refunded, $fresh->state);
        $this->assertSame('Manual bank transfer done', $fresh->staff_note);
        $this->assertSame($staff->id, (int) $fresh->actor_user_id);
        $this->assertNotNull($fresh->refunded_at);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'booking.refund_updated',
            'deduplication_key' => 'booking.refund_updated:'.$refund->id,
        ]);
    }

    private function fixture(): User
    {
        BookingSettings::create([
            'id' => 1,
            'version' => 1,
            'review_intervals' => [['weekday' => 7, 'start_minute' => 0, 'end_minute' => 60]],
            'review_target_minutes' => 30,
            'booking_horizon_days' => 2,
            'minimum_lead_minutes' => 0,
            'minimum_checkout_minutes' => 15,
        ]);
        $category = ServiceCategory::create([
            'slug' => 'local', 'name_id' => 'Local', 'name_en' => 'Local', 'image_path' => '',
            'display_order' => 0, 'is_active' => true, 'published_at' => now(),
        ]);
        $service = Service::create([
            'category_id' => $category->id, 'slug' => 'local', 'name_id' => 'Local', 'name_en' => 'Local',
            'description_id' => '', 'description_en' => '', 'long_description_id' => '', 'long_description_en' => '',
            'duration_minutes' => 60, 'price_idr' => 1, 'image_path' => '', 'gallery_paths' => [],
            'popularity' => 0, 'display_order' => 0, 'is_active' => true, 'published_at' => now(),
        ]);
        $variant = ServiceVariant::create([
            'service_id' => $service->id, 'code' => 'base', 'treatment_mode' => 'regular',
            'duration_minutes' => 60, 'price_idr' => 1, 'display_order' => 0, 'is_active' => true,
            'published_at' => now(),
        ]);
        $room = Room::create([
            'code' => 'room', 'name' => 'Room', 'type' => 'standard', 'capacity' => 4,
            'is_active' => true, 'cleaning_minutes' => 15,
        ]);
        $room->variants()->attach($variant);

        return User::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Ayu Lestari',
            'phone' => '+62 812-3456-7890',
            'service' => 'local',
            'mode' => 'regular',
            'duration' => 60,
            'extension' => null,
            'date' => '2026-10-26',
            'time' => '09:00',
            'guests' => 1,
            'notes' => null,
            'payment_preference' => 'online',
            'submission_key' => (string) Str::uuid(),
            'expected_total_price_idr' => 1,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function onlineBooking(array $overrides = []): Booking
    {
        return Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'appointment_date' => '2026-10-27',
            'appointment_time' => '10:30',
            'payment_deadline_at' => CarbonImmutable::now('UTC')->addMinutes(15),
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function paymentFor(Booking $booking, PaymentState $state, array $overrides = []): Payment
    {
        $payment = new Payment;
        $payment->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => (int) $booking->total_price_idr,
            'currency' => 'IDR',
            'state' => $state,
            'expires_at' => $booking->payment_deadline_at,
            ...$overrides,
        ])->save();

        return $payment;
    }

    private function holdFor(Booking $booking): RoomReservation
    {
        $room = Room::query()->sole();

        return RoomReservation::create([
            'booking_id' => $booking->id,
            'room_id' => $room->id,
            'starts_at' => CarbonImmutable::parse('2026-10-27 03:30:00', 'UTC'),
            'treatment_ends_at' => CarbonImmutable::parse('2026-10-27 05:00:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2026-10-27 05:15:00', 'UTC'),
            'cleaning_minutes' => 15,
        ]);
    }
}
