<?php

namespace Tests\Feature\Support;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\Payment;
use App\Support\Payments\MidtransPaymentRecorder;
use App\Support\Scheduling\ScheduleLock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class MidtransPaymentRecorderTest extends TestCase
{
    // Not RefreshDatabase: MidtransPaymentRecorder refuses to run inside an open transaction / ScheduleLock.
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

        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => 'SB-Mid-server-recorder-test',
            'services.midtrans.enabled_payments' => ['other_qris'],
        ]);

        Http::preventStrayRequests();
    }

    public function test_it_claims_pending_intent_once_and_reuses_active_snap_token(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-1',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-1',
            ], 201),
        ]);

        $deadline = CarbonImmutable::now('UTC')->addMinutes(15);
        $booking = Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'payment_deadline_at' => $deadline,
            'total_price_idr' => 265000,
        ]);

        (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'currency' => 'IDR',
            'state' => PaymentState::PendingIntent,
        ])->save();

        $recorder = app(MidtransPaymentRecorder::class);

        $first = $recorder->ensureActiveSnapIntent($booking);
        $this->assertSame(PaymentState::AwaitingCustomer, $first->state);
        $this->assertSame($booking->reference.'-1', $first->provider_order_id);
        $this->assertSame('snap-token-1', $first->snap_token);
        $this->assertSame('https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-1', $first->checkout_url);

        $second = $recorder->ensureActiveSnapIntent($booking);
        $this->assertSame($first->id, $second->id);
        Http::assertSentCount(1);
    }

    public function test_it_persists_sanitized_failure_and_increments_attempt_on_retry(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::sequence()
                ->push(['error_messages' => ['Gateway down']], 503)
                ->push([
                    'token' => 'snap-token-2',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-2',
                ], 201),
        ]);

        $booking = Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'payment_deadline_at' => CarbonImmutable::now('UTC')->addMinutes(15),
            'total_price_idr' => 265000,
        ]);

        $recorder = app(MidtransPaymentRecorder::class);

        $failed = $recorder->ensureActiveSnapIntent($booking);
        $this->assertSame(PaymentState::Failed, $failed->state);
        $this->assertSame($booking->reference.'-1', $failed->provider_order_id);
        $this->assertSame('midtrans_http_503', $failed->last_error_code);
        $this->assertNotNull($failed->last_error_message);
        $this->assertStringNotContainsString('SB-Mid-server-recorder-test', $failed->last_error_message);

        $retried = $recorder->ensureActiveSnapIntent($booking);
        $this->assertNotSame($failed->id, $retried->id);
        $this->assertSame($booking->reference.'-2', $retried->provider_order_id);
        $this->assertSame(PaymentState::AwaitingCustomer, $retried->state);
        $this->assertSame('snap-token-2', $retried->snap_token);

        Http::assertSent(fn (Request $request): bool => $request['transaction_details']['order_id'] === $booking->reference.'-2');
    }

    public function test_it_refuses_to_run_inside_open_transaction_or_on_ineligible_bookings(): void
    {
        $booking = Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'payment_deadline_at' => CarbonImmutable::now('UTC')->addMinutes(15),
        ]);

        $recorder = app(MidtransPaymentRecorder::class);

        try {
            DB::transaction(fn () => $recorder->ensureActiveSnapIntent($booking));
            $this->fail('Expected LogicException inside open transaction.');
        } catch (LogicException) {
            // Expected
        }

        try {
            (new ScheduleLock)->run(fn () => $recorder->ensureActiveSnapIntent($booking));
            $this->fail('Expected LogicException inside ScheduleLock.');
        } catch (LogicException) {
            // Expected
        }

        $expiredBooking = Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'payment_deadline_at' => CarbonImmutable::now('UTC')->subMinute(),
        ]);

        try {
            $recorder->ensureActiveSnapIntent($expiredBooking);
            $this->fail('Expected ValidationException for expired checkout.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        $atSpaBooking = Booking::factory()->create([
            'status' => BookingStatus::Pending,
            'payment_preference' => 'at_spa',
            'payment_deadline_at' => null,
        ]);

        try {
            $recorder->ensureActiveSnapIntent($atSpaBooking);
            $this->fail('Expected ValidationException for at_spa booking.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        Http::assertNothingSent();
    }
}
