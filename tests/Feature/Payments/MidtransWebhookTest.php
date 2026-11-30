<?php

namespace Tests\Feature\Payments;

use App\Actions\CancelBooking;
use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\Booking;
use App\Models\OutboxMessage;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\Room;
use App\Models\RoomReservation;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceVariant;
use App\Models\User;
use App\Support\ActionContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MidtransWebhookTest extends TestCase
{
    // Not RefreshDatabase: refund flows refuse to run inside an open test transaction.
    use DatabaseMigrations;

    private const SERVER_KEY = 'SB-Mid-server-recorder-test';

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

        config([
            'booking.online_payments_enabled' => true,
            'booking.scheduling_enabled' => false,
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => self::SERVER_KEY,
            'services.midtrans.enabled_payments' => ['other_qris'],
        ]);

        Http::preventStrayRequests();
    }

    public function test_the_endpoint_is_unavailable_until_online_payments_are_enabled(): void
    {
        $booking = $this->onlineBooking();

        config(['booking.online_payments_enabled' => false]);
        $this->sendWebhook($this->payload($booking->reference.'-1'))->assertStatus(503);

        $this->assertDatabaseCount('payment_webhook_events', 0);
        $this->assertDatabaseCount('outbox_messages', 0);
    }

    public function test_it_rejects_bad_signatures_tampered_amounts_wrong_currency_and_unknown_orders(): void
    {
        $booking = $this->onlineBooking();
        $orderId = $booking->reference.'-1';

        $missingSignature = $this->payload($orderId);
        unset($missingSignature['signature_key']);
        $this->sendWebhook($missingSignature)->assertStatus(400);

        $this->sendWebhook($this->payload($orderId, ['signature_key' => str_repeat('0', 128)]))
            ->assertStatus(403);

        $this->sendWebhook($this->payload($orderId, ['gross_amount' => '1000.00']))
            ->assertStatus(403);

        $this->sendWebhook($this->payload($orderId, ['currency' => 'USD']))
            ->assertStatus(403);

        $this->sendWebhook($this->payload('SJ-UNKNOWN-ORDER-1'))
            ->assertStatus(404);

        $this->assertDatabaseCount('payment_webhook_events', 0);
        $this->assertDatabaseCount('outbox_messages', 0);
        $this->assertSame(BookingStatus::AwaitingPayment, $booking->fresh()->status);
        $this->assertSame(PaymentState::AwaitingCustomer, $this->latestPayment($booking)->state);
    }

    public function test_settlement_confirms_the_booking_once_and_replays_never_duplicate(): void
    {
        $booking = $this->onlineBooking();
        $hold = $this->hold($booking);
        $payload = $this->payload($booking->reference.'-1', ['transaction_id' => 'tx-dedupe-1']);

        $this->sendWebhook($payload)->assertOk();

        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertSame(BookingStatus::AwaitingPayment, $booking->fresh()->status);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'payment.webhook.received',
            'deduplication_key' => 'payment.webhook.received:1',
        ]);

        $this->dispatchOutbox();

        $settled = $booking->fresh();
        $payment = $this->latestPayment($booking);
        $event = PaymentWebhookEvent::query()->sole();

        $this->assertSame(BookingStatus::Confirmed, $settled->status);
        $this->assertSame(2, $settled->booking_version);
        $this->assertNotNull($settled->approved_at);
        $this->assertSame(PaymentState::Paid, $payment->state);
        $this->assertSame('qris', $payment->payment_channel);
        $this->assertSame('tx-dedupe-1', $payment->provider_transaction_id);
        $this->assertNotNull($payment->paid_at);
        $this->assertNull($hold->fresh()->released_at);
        $this->assertSame('confirmed', $event->outcome);
        $this->assertNotNull($event->processed_at);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'booking.confirmed',
            'deduplication_key' => "booking.confirmed:{$booking->id}:2",
        ]);

        $outboxMessages = OutboxMessage::query()->count();

        $this->sendWebhook($payload)->assertOk();
        $this->dispatchOutbox();

        $this->assertSame(2, $booking->fresh()->booking_version);
        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertSame($outboxMessages, OutboxMessage::query()->count());
        $this->assertSame(PaymentState::Paid, $this->latestPayment($booking)->state);
    }

    public function test_an_intermediate_pending_notification_is_stored_but_leaves_the_checkout_open(): void
    {
        $booking = $this->onlineBooking();

        $this->sendWebhook($this->payload($booking->reference.'-1', [
            'transaction_status' => 'pending',
            'fraud_status' => null,
        ]))->assertOk();

        $this->dispatchOutbox();

        $this->assertSame(BookingStatus::AwaitingPayment, $booking->fresh()->status);
        $this->assertSame(PaymentState::AwaitingCustomer, $this->latestPayment($booking)->state);
        $this->assertSame('ignored_pending', PaymentWebhookEvent::query()->sole()->outcome);
        $this->assertDatabaseMissing('outbox_messages', ['type' => 'booking.confirmed']);
    }

    public function test_expire_and_cancel_notifications_cancel_bookings_and_release_their_holds(): void
    {
        $expiring = $this->onlineBooking();
        $expireHold = $this->hold($expiring);

        $this->sendWebhook($this->payload($expiring->reference.'-1', [
            'status_code' => '202',
            'transaction_status' => 'expire',
            'fraud_status' => null,
        ]))->assertOk();
        $this->dispatchOutbox();

        $expiring = $expiring->fresh();
        $this->assertSame(BookingStatus::Cancelled, $expiring->status);
        $this->assertSame('payment_expired', $expiring->refund_reason);
        $this->assertSame(PaymentState::Expired, $this->latestPayment($expiring)->state);
        $this->assertNotNull($expireHold->fresh()->released_at);
        $this->assertSame('payment_expired', $expireHold->fresh()->release_reason);
        $this->assertSame(
            'closed_expire',
            PaymentWebhookEvent::query()->where('provider_order_id', $expiring->reference.'-1')->sole()->outcome,
        );

        $cancelled = $this->onlineBooking();
        $cancelHold = $this->hold($cancelled);

        $this->sendWebhook($this->payload($cancelled->reference.'-1', [
            'transaction_status' => 'cancel',
            'fraud_status' => null,
        ]))->assertOk();
        $this->dispatchOutbox();

        $cancelled = $cancelled->fresh();
        $this->assertSame(BookingStatus::Cancelled, $cancelled->status);
        $this->assertSame('payment_cancelled', $cancelled->refund_reason);
        $this->assertSame(PaymentState::Cancelled, $this->latestPayment($cancelled)->state);
        $this->assertNotNull($cancelHold->fresh()->released_at);
        $this->assertSame('payment_cancelled', $cancelHold->fresh()->release_reason);
    }

    public function test_settlement_auto_declines_pending_pay_at_spa_bookings_that_can_no_longer_be_served(): void
    {
        config(['booking.scheduling_enabled' => true]);

        $variant = $this->catalogVariant();
        $room = Room::create([
            'code' => 'WEBHOOK-ROOM',
            'name' => 'Webhook Room',
            'type' => 'Private',
            'capacity' => 2,
            'is_active' => true,
            'cleaning_minutes' => 15,
        ]);
        $room->variants()->attach($variant->id);

        $startsAt = CarbonImmutable::now('UTC')->addDay()->setTime(3, 0);
        $treatmentEndsAt = $startsAt->addMinutes(90);

        $held = $this->onlineBooking([
            'service_id' => $variant->service_id,
            'service_variant_id' => $variant->id,
        ]);
        $this->hold($held, $room, $startsAt, $treatmentEndsAt->addMinutes(15));

        $pending = Booking::factory()->create([
            'status' => BookingStatus::Pending,
            'payment_preference' => 'at_spa',
            'service_id' => $variant->service_id,
            'service_variant_id' => $variant->id,
            'starts_at' => $startsAt,
            'treatment_ends_at' => $treatmentEndsAt,
            'appointment_date' => $startsAt->setTimezone('Asia/Jakarta')->format('Y-m-d'),
            'appointment_time' => '10:00',
        ]);

        $this->sendWebhook($this->payload($held->reference.'-1'))->assertOk();
        $this->dispatchOutbox();

        $this->assertSame(BookingStatus::Confirmed, $held->fresh()->status);
        $this->assertSame(BookingStatus::Cancelled, $pending->fresh()->status);
        $this->assertSame('slot_full', $pending->fresh()->refund_reason);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'booking.cancelled',
            'deduplication_key' => "booking.cancelled:{$pending->id}:2",
        ]);
    }

    public function test_a_late_settlement_after_expiry_keeps_the_booking_cancelled_and_falls_back_to_a_manual_refund(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/refund' => Http::response([
                'status_code' => '412',
                'status_message' => 'QRIS acquirer requires manual refund',
            ], 412),
        ]);

        $booking = $this->onlineBooking();
        $hold = $this->hold($booking);
        $orderId = $booking->reference.'-1';

        $this->sendWebhook($this->payload($orderId, [
            'status_code' => '202',
            'transaction_status' => 'expire',
            'fraud_status' => null,
        ]))->assertOk();
        $this->dispatchOutbox();
        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);

        $this->sendWebhook($this->payload($orderId, ['transaction_id' => 'tx-late-1']))->assertOk();
        $this->dispatchOutbox();

        $payment = $this->latestPayment($booking);
        $booking = $booking->fresh();
        $refund = PaymentRefund::query()->sole();
        $lateEvent = PaymentWebhookEvent::query()->where('provider_transaction_id', 'tx-late-1')->sole();

        $this->assertSame(BookingStatus::Cancelled, $booking->status);
        $this->assertSame('late_payment_after_expiry', $booking->refund_reason);
        $this->assertNotNull($booking->refund_eligible_at);
        $this->assertSame(PaymentState::LatePaidRefundNeeded, $payment->state);
        $this->assertSame('qris', $payment->payment_channel);
        $this->assertSame('tx-late-1', $payment->provider_transaction_id);
        $this->assertNotNull($payment->paid_at);
        $this->assertNotNull($hold->fresh()->released_at);
        $this->assertSame('late_payment_refund_due', $lateEvent->outcome);

        $this->assertSame('late_payment_after_expiry', $refund->trigger);
        $this->assertSame(RefundState::RefundDue, $refund->state);
        $this->assertSame('manual_fallback', $refund->mode);
        $this->assertSame(265000, $refund->amount_idr);
        $this->assertStringContainsString('manual refund', (string) $refund->provider_status_message);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'payment.refund.process',
            'deduplication_key' => 'payment.refund.process:'.$payment->id.':late_payment_after_expiry',
        ]);
        $this->assertDatabaseMissing('outbox_messages', ['type' => 'booking.refund_updated']);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'telegram.payment.alert',
            'deduplication_key' => 'telegram.payment.alert:'.$refund->id,
        ]);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.sandbox.midtrans.com/v2/'.rawurlencode($orderId).'/refund');
    }

    public function test_staff_cancelling_a_paid_booking_queues_and_completes_its_gateway_refund(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/refund' => Http::response([
                'status_code' => '200',
                'status_message' => 'Refund accepted',
            ]),
        ]);

        $staff = User::factory()->bookingStaff()->create();
        $booking = $this->onlineBooking(['status' => BookingStatus::Confirmed]);
        $payment = $this->latestPayment($booking);
        $payment->forceFill([
            'state' => PaymentState::Paid,
            'paid_at' => CarbonImmutable::now('UTC'),
            'payment_channel' => 'qris',
        ])->save();
        $hold = $this->hold($booking);

        (new CancelBooking)($staff, $booking->id, BookingStatus::Confirmed, null, new ActionContext('dashboard'));

        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'payment.refund.process',
            'deduplication_key' => 'payment.refund.process:'.$payment->id.':staff_cancel',
        ]);

        $this->dispatchOutbox();

        $refund = PaymentRefund::query()->sole();
        $this->assertSame(RefundState::Refunded, $refund->state);
        $this->assertSame('midtrans_api', $refund->mode);
        $this->assertSame('staff_cancel', $refund->trigger);
        $this->assertSame('SJ-R-'.$refund->id, $refund->provider_refund_key);
        $this->assertNotNull($refund->refunded_at);
        $this->assertNotNull($hold->fresh()->released_at);
        $this->assertSame('booking_cancelled', $hold->fresh()->release_reason);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'booking.refund_updated',
            'deduplication_key' => 'booking.refund_updated:'.$refund->id,
        ]);
    }

    public function test_admins_mark_a_refund_due_booking_as_refunded_through_the_route(): void
    {
        $staff = User::factory()->bookingStaff()->create();
        $booking = $this->onlineBooking(['status' => BookingStatus::Cancelled]);
        $payment = $this->latestPayment($booking);
        $payment->forceFill(['state' => PaymentState::Paid, 'paid_at' => CarbonImmutable::now('UTC')])->save();

        $refund = (new PaymentRefund)->forceFill([
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
            'idempotency_key' => 'refund:'.$payment->id.':staff_cancel',
            'trigger' => 'staff_cancel',
            'amount_idr' => 265000,
            'mode' => 'manual_fallback',
            'state' => RefundState::RefundDue,
            'provider_status_message' => 'QRIS acquirer requires manual refund',
        ]);
        $refund->save();

        $this->actingAs(User::factory()->create())
            ->patch(route('admin.bookings.refund', $booking), ['note' => 'Transferred via BCA'])
            ->assertForbidden();

        $this->actingAs($staff)
            ->patch(route('admin.bookings.refund', $booking), ['note' => 'Transferred via BCA'])
            ->assertStatus(303)
            ->assertRedirect(route('admin.bookings.show', $booking));

        $refund->refresh();
        $this->assertSame(RefundState::Refunded, $refund->state);
        $this->assertSame('manual_fallback', $refund->mode);
        $this->assertSame('Transferred via BCA', $refund->staff_note);
        $this->assertSame($staff->id, $refund->actor_user_id);
        $this->assertNotNull($refund->refunded_at);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'booking.refund_updated',
            'deduplication_key' => 'booking.refund_updated:'.$refund->id,
        ]);

        // Nothing is left to complete the second time.
        $this->actingAs($staff)
            ->from(route('admin.bookings.show', $booking))
            ->patch(route('admin.bookings.refund', $booking))
            ->assertRedirect(route('admin.bookings.show', $booking))
            ->assertSessionHasErrors('refund');
    }

    /** @param array<string, mixed> $overrides */
    private function onlineBooking(array $overrides = []): Booking
    {
        $booking = Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'payment_deadline_at' => CarbonImmutable::now('UTC')->addMinutes(15),
            'total_price_idr' => 265000,
            ...$overrides,
        ]);

        $this->payment($booking, PaymentState::AwaitingCustomer);

        return $booking;
    }

    private function payment(Booking $booking, PaymentState $state): Payment
    {
        $payment = (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'currency' => 'IDR',
            'state' => $state,
            'snap_token' => $state === PaymentState::AwaitingCustomer ? 'e2e-snap-token-'.$booking->reference : null,
            'checkout_url' => $state === PaymentState::AwaitingCustomer ? 'https://app.sandbox.midtrans.com/snap/vtweb/'.$booking->reference : null,
            'expires_at' => $booking->payment_deadline_at,
        ]);
        $payment->save();

        return $payment;
    }

    private function latestPayment(Booking $booking): Payment
    {
        return Payment::query()->where('booking_id', $booking->id)->orderByDesc('id')->firstOrFail();
    }

    private function hold(
        Booking $booking,
        ?Room $room = null,
        ?CarbonImmutable $startsAt = null,
        ?CarbonImmutable $endsAt = null,
    ): RoomReservation {
        $startsAt ??= CarbonImmutable::now('UTC')->addDay()->setTime(3, 0);
        $endsAt ??= $startsAt->addMinutes(105);
        $room ??= Room::create([
            'code' => 'webhook-'.mb_strtolower(bin2hex(random_bytes(4))),
            'name' => 'Webhook Room',
            'type' => 'Private',
            'capacity' => 2,
            'is_active' => true,
            'cleaning_minutes' => 15,
        ]);

        return RoomReservation::create([
            'booking_id' => $booking->id,
            'room_id' => $room->id,
            'starts_at' => $startsAt,
            'treatment_ends_at' => $endsAt->subMinutes(15),
            'ends_at' => $endsAt,
            'cleaning_minutes' => 15,
        ]);
    }

    private function catalogVariant(): ServiceVariant
    {
        $category = ServiceCategory::forceCreate([
            'slug' => 'webhook',
            'name_id' => 'Webhook',
            'name_en' => 'Webhook',
            'image_path' => '',
            'display_order' => 0,
            'is_active' => true,
            'published_at' => now(),
        ]);
        $service = Service::forceCreate([
            'category_id' => $category->id,
            'slug' => 'webhook-test',
            'name_id' => 'Webhook',
            'name_en' => 'Webhook',
            'description_id' => '',
            'description_en' => '',
            'long_description_id' => '',
            'long_description_en' => '',
            'duration_minutes' => 90,
            'price_idr' => 265000,
            'image_path' => '',
            'gallery_paths' => [],
            'popularity' => 0,
            'display_order' => 0,
            'is_active' => true,
            'published_at' => now(),
        ]);

        return ServiceVariant::create([
            'service_id' => $service->id,
            'code' => 'webhook-regular-90',
            'treatment_mode' => 'regular',
            'duration_minutes' => 90,
            'price_idr' => 265000,
            'display_order' => 0,
            'is_active' => true,
            'published_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function payload(string $orderId, array $overrides = []): array
    {
        $payload = [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '265000.00',
            'currency' => 'IDR',
            'payment_type' => 'qris',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'transaction_id' => 'tx-'.bin2hex(random_bytes(8)),
            ...$overrides,
        ];

        if (! array_key_exists('signature_key', $overrides)) {
            $payload['signature_key'] = hash(
                'sha512',
                $payload['order_id'].$payload['status_code'].$payload['gross_amount'].self::SERVER_KEY,
            );
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function sendWebhook(array $payload): TestResponse
    {
        return $this->postJson('/webhooks/midtrans', $payload, ['Accept' => 'application/json']);
    }

    private function dispatchOutbox(): void
    {
        $this->artisan('outbox:dispatch')->assertExitCode(0);
    }
}
