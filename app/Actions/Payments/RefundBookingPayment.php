<?php

namespace App\Actions\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\Outbox\OutboxWriter;
use App\Support\Payments\MidtransGatewayException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Requests a Midtrans refund for a paid online booking, falling back to the
 * staff refund_due queue whenever the acquirer refuses an API refund.
 */
final class RefundBookingPayment
{
    private const TRIGGERS = ['customer_cancel', 'staff_cancel', 'late_payment_after_expiry'];

    public function __construct(private readonly PaymentGateway $gateway) {}

    public function __invoke(int $bookingId, string $trigger): ?PaymentRefund
    {
        if (! in_array($trigger, self::TRIGGERS, true)) {
            throw new LogicException("Unsupported refund trigger [{$trigger}].");
        }

        if (DB::transactionLevel() > 0) {
            throw new LogicException('Midtrans refunds must run outside database transactions and schedule locks.');
        }

        if (! Schema::hasTable('payments') || ! Schema::hasTable('payment_refunds')) {
            return null;
        }

        $claimed = $this->claim($bookingId, $trigger);

        if ($claimed === null) {
            return null;
        }

        [$orderId, $amountIdr, $refundId, $refundKey] = $claimed;

        try {
            $result = $this->gateway->refundTransaction($orderId, $refundKey, $amountIdr, 'Booking cancelled');
        } catch (MidtransGatewayException $exception) {
            if (! $exception->permanent()) {
                throw $exception;
            }

            return $this->markManualFallback($refundId, $exception->safeDetail());
        }

        if (! $result['accepted']) {
            return $this->markManualFallback($refundId, $result['message']);
        }

        return DB::transaction(function () use ($refundId, $refundKey, $result): ?PaymentRefund {
            $refund = PaymentRefund::query()->whereKey($refundId)->lockForUpdate()->first();

            if (! $refund instanceof PaymentRefund || $refund->state === RefundState::Refunded) {
                return $refund;
            }

            $refund->forceFill([
                'mode' => 'midtrans_api',
                'state' => RefundState::Refunded,
                'provider_refund_key' => $refundKey,
                'provider_status_message' => mb_substr($result['message'], 0, 255),
                'refunded_at' => CarbonImmutable::now('UTC')->setMicrosecond(0),
            ])->save();

            app(OutboxWriter::class)->record('booking.refund_updated', 'booking.refund_updated:'.$refund->getKey(), [
                'booking_id' => $refund->booking_id,
                'refund_id' => $refund->getKey(),
            ]);

            return $refund;
        });
    }

    /**
     * @return array{0: string, 1: int, 2: int, 3: string}|null
     */
    private function claim(int $bookingId, string $trigger): ?array
    {
        return DB::transaction(function () use ($bookingId, $trigger): ?array {
            $payment = Payment::query()
                ->where('booking_id', $bookingId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $payment instanceof Payment
                || ! in_array($payment->state, [PaymentState::Paid, PaymentState::LatePaidRefundNeeded], true)) {
                return null;
            }

            $key = "refund:{$payment->getKey()}:{$trigger}";
            $refund = PaymentRefund::query()->where('idempotency_key', $key)->lockForUpdate()->first();

            if ($refund === null) {
                $refund = (new PaymentRefund)->forceFill([
                    'payment_id' => $payment->getKey(),
                    'booking_id' => $payment->booking_id,
                    'idempotency_key' => $key,
                    'trigger' => $trigger,
                    'amount_idr' => (int) $payment->amount_idr,
                    'mode' => 'midtrans_api',
                    'state' => RefundState::Requested,
                ]);
                $refund->save();
            } elseif ($refund->state === RefundState::Refunded || $refund->state === RefundState::RefundDue) {
                return null;
            } else {
                $refund->forceFill(['state' => RefundState::Requested])->save();
            }

            return [
                (string) $payment->provider_order_id,
                (int) $payment->amount_idr,
                (int) $refund->getKey(),
                'SJ-R-'.$refund->getKey(),
            ];
        });
    }

    private function markManualFallback(int $refundId, string $message): ?PaymentRefund
    {
        return DB::transaction(function () use ($refundId, $message): ?PaymentRefund {
            $refund = PaymentRefund::query()->whereKey($refundId)->lockForUpdate()->first();

            if (! $refund instanceof PaymentRefund || $refund->state === RefundState::Refunded) {
                return $refund;
            }

            $refund->forceFill([
                'mode' => 'manual_fallback',
                'state' => RefundState::RefundDue,
                'provider_status_message' => mb_substr(trim($message) !== '' ? $message : 'Midtrans refund not available', 0, 255),
            ])->save();

            app(OutboxWriter::class)->record('telegram.payment.alert', 'telegram.payment.alert:'.$refund->getKey(), [
                'booking_id' => $refund->booking_id,
                'refund_id' => $refund->getKey(),
                'trigger' => $refund->trigger,
            ]);

            return $refund;
        });
    }
}
