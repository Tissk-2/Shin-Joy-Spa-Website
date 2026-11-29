<?php

namespace Tests\Feature\Outbox;

use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Exceptions\Outbox\OutboxPermanentException;
use App\Exceptions\Outbox\OutboxRetryableException;
use App\Exceptions\Outbox\OutboxSkippedException;
use App\Models\Booking;
use App\Models\OutboxMessage;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\Outbox\Handlers\TelegramPaymentAlertHandler;
use App\Support\Outbox\OutboxWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramPaymentAlertHandlerTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '-1001234567890';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.booking_notifications_enabled' => true,
            'services.telegram.bot_token' => $this->token(),
            'services.telegram.staff_chat_id' => self::CHAT_ID,
            'services.telegram.message_thread_id' => null,
            'app.url' => 'https://spa.example.com',
        ]);

        Http::preventStrayRequests();
    }

    public function test_a_manual_refund_fallback_alerts_staff_with_the_reference_and_no_customer_details(): void
    {
        [$booking, $refund] = $this->refundDue();
        Http::fake([
            $this->endpoint() => Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200),
        ]);

        $this->handler()->handle($this->alert($booking, $refund));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($refund): bool {
            $text = (string) $request['text'];

            return $request->url() === $this->endpoint()
                && $request['chat_id'] === self::CHAT_ID
                && str_starts_with($text, 'URGENT — REFUND NEEDS MANUAL ACTION')
                && str_contains($text, 'Booking: SJ-ALERT-1')
                && str_contains($text, 'Reason: Payment arrived after the checkout expired.')
                && str_contains($text, 'Amount: Rp 265.000')
                && str_contains($text, 'Refund: #'.$refund->id)
                && str_contains($text, 'https://spa.example.com/admin/bookings/SJ-ALERT-1')
                && ! str_contains($text, 'Ayu Lestari')
                && ! str_contains($text, 'ayu@example.com')
                && ! str_contains($text, '+62 812-3456-7890');
        });
    }

    public function test_a_disabled_telegram_switch_skips_the_alert_without_a_call(): void
    {
        [$booking, $refund] = $this->refundDue();
        config(['services.telegram.booking_notifications_enabled' => false]);

        try {
            $this->handler()->handle($this->alert($booking, $refund));
            $this->fail('Expected the alert to be skipped.');
        } catch (OutboxSkippedException $exception) {
            $this->assertSame('disabled', $exception->reason());
        }

        Http::assertNothingSent();
    }

    public function test_missing_telegram_configuration_fails_permanently_without_a_call(): void
    {
        [$booking, $refund] = $this->refundDue();
        config(['services.telegram.staff_chat_id' => '']);

        $this->assertPermanentFailure($this->alert($booking, $refund), 'configuration');

        Http::assertNothingSent();
    }

    public function test_a_payload_that_does_not_match_the_recorded_refund_fails_permanently(): void
    {
        [$booking, $refund] = $this->refundDue();
        $message = DB::transaction(fn (): OutboxMessage => app(OutboxWriter::class)->record(
            'telegram.payment.alert',
            'telegram.payment.alert:'.$refund->id,
            [
                'booking_id' => $booking->id + 1,
                'refund_id' => $refund->id,
                'trigger' => 'late_payment_after_expiry',
            ],
        ));

        $this->assertPermanentFailure($message, 'refund_missing');

        Http::assertNothingSent();
    }

    public function test_telegram_failures_map_to_retryable_and_permanent_outbox_failures(): void
    {
        [$booking, $refund] = $this->refundDue();
        $message = $this->alert($booking, $refund);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['ok' => false], 500)
                : Http::response(['ok' => false, 'error_code' => 403], 403);
        });

        try {
            $this->handler()->handle($message);
            $this->fail('Expected a retryable outbox failure.');
        } catch (OutboxRetryableException $exception) {
            $this->assertSame('telegram_http', $exception->reason());
        }

        $this->assertPermanentFailure($message, 'telegram_http');
    }

    private function handler(): TelegramPaymentAlertHandler
    {
        return $this->app->make(TelegramPaymentAlertHandler::class);
    }

    private function alert(Booking $booking, PaymentRefund $refund): OutboxMessage
    {
        return DB::transaction(fn (): OutboxMessage => app(OutboxWriter::class)->record(
            'telegram.payment.alert',
            'telegram.payment.alert:'.$refund->id,
            [
                'booking_id' => $booking->id,
                'refund_id' => $refund->id,
                'trigger' => $refund->trigger,
            ],
        ));
    }

    /** @return array{0: Booking, 1: PaymentRefund} */
    private function refundDue(): array
    {
        $booking = Booking::factory()->create([
            'reference' => 'SJ-ALERT-1',
            'customer_name' => 'Ayu Lestari',
            'customer_email' => 'ayu@example.com',
            'customer_phone' => '+62 812-3456-7890',
        ]);
        $payment = Payment::query()->forceCreate([
            'booking_id' => $booking->id,
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'state' => PaymentState::LatePaidRefundNeeded,
        ]);
        $refund = PaymentRefund::query()->forceCreate([
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
            'idempotency_key' => 'refund:'.$payment->id.':late_payment_after_expiry',
            'trigger' => 'late_payment_after_expiry',
            'amount_idr' => 265000,
            'mode' => 'manual_fallback',
            'state' => RefundState::RefundDue,
        ]);

        return [$booking, $refund];
    }

    private function assertPermanentFailure(OutboxMessage $message, string $reason): void
    {
        try {
            $this->handler()->handle($message);
            $this->fail('Expected a permanent outbox failure.');
        } catch (OutboxPermanentException $exception) {
            $this->assertSame($reason, $exception->reason());
        }
    }

    private function token(): string
    {
        return '123456789:'.str_repeat('A', 35);
    }

    private function endpoint(): string
    {
        return 'https://api.telegram.org/bot'.$this->token().'/sendMessage';
    }
}
