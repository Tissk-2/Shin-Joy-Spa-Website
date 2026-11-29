<?php

namespace Tests\Feature\Support;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\Payments\BookingPaymentSummary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingPaymentSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_exposes_snap_token_and_checkout_url_only_when_awaiting_customer_and_allowed(): void
    {
        $deadline = CarbonImmutable::now('UTC')->addMinutes(12)->setMicrosecond(0);
        $booking = Booking::factory()->create([
            'status' => BookingStatus::AwaitingPayment,
            'payment_preference' => 'online',
            'payment_deadline_at' => $deadline,
        ]);

        $payment = (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'state' => PaymentState::AwaitingCustomer,
            'snap_token' => 'secret-snap-token',
            'checkout_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/secret-snap-token',
            'expires_at' => $deadline,
        ]);
        $payment->save();

        $summary = app(BookingPaymentSummary::class);

        $publicView = $summary->forBooking($booking, false);
        $this->assertSame([
            'state' => 'awaiting_customer',
            'deadline' => $deadline->toIso8601String(),
            'snapToken' => null,
            'checkout_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/secret-snap-token',
            'providerOrderId' => $booking->reference.'-1',
            'paymentChannel' => null,
            'paidAt' => null,
            'lastErrorMessage' => null,
            'refunds' => [],
        ], $publicView);

        $customerView = $summary->forBooking($booking, true);
        $this->assertSame('secret-snap-token', $customerView['snapToken']);

        $payment->forceFill(['expires_at' => CarbonImmutable::now('UTC')->subSecond()])->save();
        $expiredView = $summary->forBooking($booking->fresh(), true);
        $this->assertNull($expiredView['snapToken']);
        $this->assertNull($expiredView['checkout_url']);
    }

    public function test_refund_states_take_precedence_and_map_refund_entries(): void
    {
        $paidAt = CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC');
        $refundedAt = CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC');

        $booking = Booking::factory()->create([
            'status' => BookingStatus::Cancelled,
            'payment_preference' => 'online',
        ]);

        $payment = (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'payment_channel' => 'qris',
            'state' => PaymentState::Paid,
            'paid_at' => $paidAt,
        ]);
        $payment->save();

        $summary = app(BookingPaymentSummary::class);
        $paidDto = $summary->forBooking($booking);
        $this->assertSame('paid', $paidDto['state']);
        $this->assertSame('qris', $paidDto['paymentChannel']);
        $this->assertSame($paidAt->toIso8601String(), $paidDto['paidAt']);

        $refund = (new PaymentRefund)->forceFill([
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
            'idempotency_key' => "refund:{$payment->id}:customer_cancel",
            'trigger' => 'customer_cancel',
            'amount_idr' => 265000,
            'mode' => 'manual_fallback',
            'state' => RefundState::RefundDue,
            'staff_note' => 'Waiting manual bank transfer',
        ]);
        $refund->save();

        $dueDto = $summary->forBooking($booking->fresh());
        $this->assertSame('refund_due', $dueDto['state']);
        $this->assertSame([[
            'id' => $refund->id,
            'state' => 'refund_due',
            'mode' => 'manual_fallback',
            'amountIdr' => 265000,
            'trigger' => 'customer_cancel',
            'staffNote' => 'Waiting manual bank transfer',
            'refundedAt' => null,
        ]], $dueDto['refunds']);

        $refund->forceFill([
            'state' => RefundState::Refunded,
            'refunded_at' => $refundedAt,
        ])->save();

        $refundedDto = $summary->forBooking($booking->fresh());
        $this->assertSame('refunded', $refundedDto['state']);
        $this->assertSame($refundedAt->toIso8601String(), $refundedDto['refunds'][0]['refundedAt']);
    }

    public function test_late_paid_without_refund_row_reports_refund_due(): void
    {
        $booking = Booking::factory()->create([
            'status' => BookingStatus::Cancelled,
            'payment_preference' => 'online',
        ]);

        (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'state' => PaymentState::LatePaidRefundNeeded,
        ])->save();

        $this->assertSame('refund_due', app(BookingPaymentSummary::class)->forBooking($booking)['state']);
    }
}
