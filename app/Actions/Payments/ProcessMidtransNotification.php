<?php

namespace App\Actions\Payments;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\RoomReservation;
use App\Support\ActionContext;
use App\Support\Bookings\BookingMutation;
use App\Support\Bookings\BookingStateWriter;
use App\Support\Outbox\OutboxWriter;
use App\Support\Scheduling\AutoDeclineUnfillablePending;
use App\Support\Scheduling\RoomAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * Applies one stored Midtrans notification to its payment and booking.
 *
 * The controller has already verified the signature and the amount; this action
 * re-checks the amount, then owns the state machine. A late settlement on a
 * cancelled booking is refunded synchronously after the booking transaction, so
 * a single outbox dispatch both records and attempts the refund.
 */
final class ProcessMidtransNotification
{
    public function __invoke(PaymentWebhookEvent $event): void
    {
        $payment = Payment::query()
            ->where('provider_order_id', $event->provider_order_id)
            ->orderByDesc('id')
            ->first();

        if (! $payment instanceof Payment) {
            $this->finish($event, 'unknown_order');

            return;
        }

        if (! $this->amountMatches($payment, $event)) {
            $this->finish($event, 'amount_mismatch');

            return;
        }

        $status = strtolower(trim((string) $event->transaction_status));
        $fraud = strtolower(trim((string) ($event->fraud_status ?? '')));

        if ($status === 'settlement' || ($status === 'capture' && $fraud === 'accept')) {
            $this->settle($event, $payment);

            return;
        }

        if (in_array($status, ['expire', 'cancel', 'deny'], true)) {
            $this->close($event, $payment, $status);

            return;
        }

        // pending and challenge notifications leave the checkout open.
        $this->finish($event, 'ignored_'.$status);
    }

    private function settle(PaymentWebhookEvent $event, Payment $payment): void
    {
        [$outcome, $refundLate] = (new BookingMutation)->run($payment->booking_id, function (Booking $booking) use ($event, $payment): array {
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now('UTC')->setMicrosecond(0);

            if ($booking->status === BookingStatus::Cancelled) {
                if (! $locked->state->isSettled()) {
                    $locked->forceFill([
                        'state' => PaymentState::LatePaidRefundNeeded,
                        'paid_at' => $now,
                        'payment_channel' => $this->paymentChannel($event),
                        'provider_transaction_id' => $this->transactionId($event),
                    ])->save();
                }

                $booking->refund_eligible_at = $now;
                $booking->refund_reason = 'late_payment_after_expiry';
                $booking->save();

                app(OutboxWriter::class)->record(
                    'payment.refund.process',
                    'payment.refund.process:'.$locked->getKey().':late_payment_after_expiry',
                    [
                        'booking_id' => $booking->getKey(),
                        'payment_id' => $locked->getKey(),
                        'trigger' => 'late_payment_after_expiry',
                    ],
                );

                return ['late_payment_refund_due', true];
            }

            if (! $locked->state->isSettled()) {
                $locked->forceFill([
                    'state' => PaymentState::Paid,
                    'paid_at' => $now,
                    'payment_channel' => $this->paymentChannel($event),
                    'provider_transaction_id' => $this->transactionId($event),
                ])->save();
            }

            if ($booking->status !== BookingStatus::AwaitingPayment) {
                // Manual approval or a replay already confirmed this booking.
                return ['marked_paid', false];
            }

            $reservation = Schema::hasTable('room_reservations')
                ? RoomReservation::query()
                    ->where('booking_id', $booking->getKey())
                    ->whereNull('released_at')
                    ->lockForUpdate()
                    ->first()
                : null;

            $booking->approved_at ??= $now;
            (new BookingStateWriter)->transitionLocked(
                $booking,
                BookingStatus::Confirmed,
                null,
                null,
                new ActionContext('system'),
            );

            $start = $reservation !== null
                ? CarbonImmutable::instance($reservation->starts_at)->utc()
                : $booking->starts_at?->utc();
            $end = $reservation !== null
                ? CarbonImmutable::instance($reservation->ends_at)->utc()
                : $booking->treatment_ends_at?->utc();

            if ($start !== null && $end !== null && config('booking.scheduling_enabled') === true) {
                (new AutoDeclineUnfillablePending)->declineLocked($start, $end, $booking->getKey());
            }

            return ['confirmed', false];
        });

        if ($refundLate) {
            (app(RefundBookingPayment::class))($payment->booking_id, 'late_payment_after_expiry');
        }

        $this->finish($event, $outcome);
    }

    private function close(PaymentWebhookEvent $event, Payment $payment, string $status): void
    {
        $closedState = match ($status) {
            'expire' => PaymentState::Expired,
            'cancel' => PaymentState::Cancelled,
            'deny' => PaymentState::Failed,
        };

        $outcome = (new BookingMutation)->run($payment->booking_id, function (Booking $booking) use ($event, $payment, $closedState, $status): string {
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($locked->state, [PaymentState::PendingIntent, PaymentState::AwaitingCustomer, PaymentState::Failed], true)) {
                $locked->forceFill([
                    'state' => $closedState,
                    'payment_channel' => $this->paymentChannel($event),
                    'provider_transaction_id' => $this->transactionId($event),
                ])->save();
            }

            if ($booking->status !== BookingStatus::AwaitingPayment) {
                return 'ignored_'.$status;
            }

            $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
            $booking->refund_reason = $status === 'expire' ? 'payment_expired' : 'payment_cancelled';

            if (Schema::hasTable('room_reservations')) {
                $reservation = RoomReservation::query()->where('booking_id', $booking->getKey())->lockForUpdate()->first();
                if ($reservation && $reservation->released_at === null && $now->lessThan($reservation->ends_at)) {
                    (new RoomAllocator)->releaseLocked($booking, 'payment_'.($status === 'expire' ? 'expired' : 'cancelled'), $now);
                }
            }

            (new BookingStateWriter)->transitionLocked(
                $booking,
                BookingStatus::Cancelled,
                null,
                null,
                new ActionContext('system'),
            );

            return 'closed_'.$status;
        });

        $this->finish($event, $outcome);
    }

    private function amountMatches(Payment $payment, PaymentWebhookEvent $event): bool
    {
        $gross = $event->gross_amount;
        $currency = strtoupper((string) ($event->payload['currency'] ?? 'IDR'));

        return is_string($gross)
            && is_numeric($gross)
            && $currency === strtoupper((string) $payment->currency)
            && abs((float) $gross - (float) $payment->amount_idr) < 0.005;
    }

    private function paymentChannel(PaymentWebhookEvent $event): ?string
    {
        $type = $event->payload['payment_type'] ?? null;
        $value = is_string($type) ? trim($type) : '';

        return $value === '' ? null : mb_substr($value, 0, 32);
    }

    private function transactionId(PaymentWebhookEvent $event): ?string
    {
        $id = $event->payload['transaction_id'] ?? $event->provider_transaction_id;
        $value = is_string($id) ? trim($id) : '';

        return $value === '' ? null : mb_substr($value, 0, 100);
    }

    private function finish(PaymentWebhookEvent $event, string $outcome): void
    {
        $fresh = PaymentWebhookEvent::query()->whereKey($event->getKey())->first();

        if (! $fresh instanceof PaymentWebhookEvent || $fresh->processed_at !== null) {
            return;
        }

        $fresh->forceFill([
            'processed_at' => CarbonImmutable::now('UTC')->setMicrosecond(0),
            'outcome' => mb_substr($outcome, 0, 64),
        ])->save();
    }
}
