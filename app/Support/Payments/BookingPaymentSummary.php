<?php

namespace App\Support\Payments;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PaymentRefund;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class BookingPaymentSummary
{
    /**
     * Rich payment and refund summary DTO for customer/admin presenters and notifications.
     *
     * @return array{
     *     state: string,
     *     deadline: ?string,
     *     snapToken: ?string,
     *     checkout_url: ?string,
     *     providerOrderId: ?string,
     *     paymentChannel: ?string,
     *     paidAt: ?string,
     *     lastErrorMessage: ?string,
     *     refunds: list<array{id: int, state: string, mode: string, amountIdr: int, trigger: string, staffNote: ?string, refundedAt: ?string}>
     * }
     */
    public function forBooking(Booking $booking, bool $includeCustomerSnap = false): array
    {
        $payment = $this->resolveLatestPayment($booking);
        $refunds = $this->resolveRefunds($booking);

        $state = $this->resolveState($booking, $payment, $refunds);

        $isUnexpiredSnap = $payment !== null
            && $payment->state === PaymentState::AwaitingCustomer
            && ($payment->expires_at === null || $payment->expires_at->isFuture());

        $snapToken = $includeCustomerSnap
            && $isUnexpiredSnap
            && $booking->status === BookingStatus::AwaitingPayment
            && is_string($payment->snap_token)
            && $payment->snap_token !== ''
            ? $payment->snap_token
            : null;

        return [
            'state' => $state,
            'deadline' => $booking->payment_deadline_at?->toIso8601String(),
            'snapToken' => $snapToken,
            'checkout_url' => $isUnexpiredSnap ? $payment->checkout_url : null,
            'providerOrderId' => $payment?->provider_order_id,
            'paymentChannel' => $payment?->payment_channel,
            'paidAt' => $payment?->paid_at?->toIso8601String(),
            'lastErrorMessage' => $payment?->last_error_message,
            'refunds' => $refunds->map(static fn (PaymentRefund $refund): array => [
                'id' => (int) $refund->id,
                'state' => $refund->state->value,
                'mode' => (string) $refund->mode,
                'amountIdr' => (int) $refund->amount_idr,
                'trigger' => (string) $refund->trigger,
                'staffNote' => $refund->staff_note,
                'refundedAt' => $refund->refunded_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    private function resolveLatestPayment(Booking $booking): ?Payment
    {
        if ($booking->relationLoaded('latestPayment')) {
            return $booking->getRelation('latestPayment');
        }

        if ($booking->relationLoaded('payments')) {
            /** @var Collection<int, Payment> $payments */
            $payments = $booking->getRelation('payments');

            return $payments->sortByDesc('id')->first();
        }

        if (! $booking->exists || ! Schema::hasTable('payments')) {
            return null;
        }

        return $booking->latestPayment()->first();
    }

    /**
     * @return Collection<int, PaymentRefund>
     */
    private function resolveRefunds(Booking $booking): Collection
    {
        if ($booking->relationLoaded('refunds')) {
            /** @var Collection<int, PaymentRefund> $refunds */
            $refunds = $booking->getRelation('refunds');

            return $refunds->sortBy('id')->values();
        }

        if (! $booking->exists || ! Schema::hasTable('payment_refunds')) {
            return new Collection;
        }

        return $booking->refunds()->get();
    }

    /**
     * @param  Collection<int, PaymentRefund>  $refunds
     */
    private function resolveState(Booking $booking, ?Payment $payment, Collection $refunds): string
    {
        if ($refunds->contains(static fn (PaymentRefund $refund): bool => in_array($refund->state, [RefundState::RefundDue, RefundState::Failed], true))) {
            return 'refund_due';
        }

        if ($refunds->contains(static fn (PaymentRefund $refund): bool => $refund->state === RefundState::Requested)) {
            return 'refund_requested';
        }

        if ($refunds->contains(static fn (PaymentRefund $refund): bool => $refund->state === RefundState::Refunded)) {
            return 'refunded';
        }

        if ($payment !== null) {
            return match ($payment->state) {
                PaymentState::PendingIntent => 'pending_intent',
                PaymentState::AwaitingCustomer => 'awaiting_customer',
                PaymentState::Paid => 'paid',
                PaymentState::Expired => 'expired',
                PaymentState::Failed => 'failed',
                PaymentState::Cancelled => 'cancelled',
                PaymentState::LatePaidRefundNeeded => 'refund_due',
            };
        }

        return $booking->payment_preference === 'at_spa' ? 'at_spa_unrecorded' : 'unknown';
    }
}
