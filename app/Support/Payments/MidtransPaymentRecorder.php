<?php

namespace App\Support\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Models\Booking;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class MidtransPaymentRecorder
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    public function ensureActiveSnapIntent(Booking $booking): Payment
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Midtrans Snap creation must run outside database transactions and schedule locks.');
        }

        /** @var array{payment: Payment, needs_snap: bool, booking: Booking, expires_at: CarbonImmutable} $claimed */
        $claimed = DB::transaction(function () use ($booking): array {
            $lockedBooking = Booking::query()
                ->whereKey($booking->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedBooking->status !== BookingStatus::AwaitingPayment
                || $lockedBooking->payment_preference !== 'online'
                || $lockedBooking->payment_deadline_at === null
                || ! $lockedBooking->payment_deadline_at->isFuture()
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Online payment is not available for this booking.',
                ]);
            }

            $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
            $expiresAt = $lockedBooking->payment_deadline_at->utc();

            $latest = Payment::query()
                ->where('booking_id', $lockedBooking->getKey())
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (
                $latest !== null
                && $latest->state === PaymentState::AwaitingCustomer
                && is_string($latest->snap_token)
                && $latest->snap_token !== ''
                && $latest->expires_at !== null
                && $latest->expires_at->greaterThan($now)
            ) {
                return [
                    'payment' => $latest,
                    'needs_snap' => false,
                    'booking' => $lockedBooking,
                    'expires_at' => $expiresAt,
                ];
            }

            if ($latest !== null && $latest->state->isSettled()) {
                return [
                    'payment' => $latest,
                    'needs_snap' => false,
                    'booking' => $lockedBooking,
                    'expires_at' => $expiresAt,
                ];
            }

            if (
                $latest !== null
                && $latest->state === PaymentState::PendingIntent
                && ($latest->snap_token === null || $latest->snap_token === '')
            ) {
                $latest->forceFill(['expires_at' => $expiresAt])->save();

                return [
                    'payment' => $latest,
                    'needs_snap' => true,
                    'booking' => $lockedBooking,
                    'expires_at' => $expiresAt,
                ];
            }

            $attempt = Payment::query()
                ->where('booking_id', $lockedBooking->getKey())
                ->count() + 1;

            $payment = new Payment;
            $payment->forceFill([
                'booking_id' => $lockedBooking->getKey(),
                'provider' => 'midtrans',
                'provider_order_id' => "{$lockedBooking->reference}-{$attempt}",
                'amount_idr' => (int) $lockedBooking->total_price_idr,
                'currency' => 'IDR',
                'state' => PaymentState::PendingIntent,
                'expires_at' => $expiresAt,
            ])->save();

            return [
                'payment' => $payment,
                'needs_snap' => true,
                'booking' => $lockedBooking,
                'expires_at' => $expiresAt,
            ];
        });

        if (! $claimed['needs_snap']) {
            return $claimed['payment'];
        }

        try {
            $snap = $this->gateway->createSnapTransaction(
                $claimed['booking'],
                $claimed['payment'],
                $claimed['expires_at'],
            );
        } catch (Throwable $exception) {
            $errorCode = $exception instanceof MidtransGatewayException
                ? ($exception->errorCode() ?? ($exception->httpStatus() !== null ? 'http_'.$exception->httpStatus() : 'gateway_error'))
                : 'gateway_error';
            $errorMessage = $exception instanceof MidtransGatewayException
                ? $exception->safeDetail()
                : 'Unable to initialize online payment. Please try again.';

            return DB::transaction(function () use ($claimed, $errorCode, $errorMessage): Payment {
                $fresh = Payment::query()
                    ->whereKey($claimed['payment']->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($fresh->state === PaymentState::PendingIntent) {
                    $fresh->forceFill([
                        'state' => PaymentState::Failed,
                        'last_error_code' => mb_substr($errorCode, 0, 64),
                        'last_error_message' => mb_substr($errorMessage, 0, 255),
                    ])->save();
                }

                return $fresh;
            });
        }

        return DB::transaction(function () use ($claimed, $snap): Payment {
            $fresh = Payment::query()
                ->whereKey($claimed['payment']->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($fresh->state === PaymentState::PendingIntent) {
                $fresh->forceFill([
                    'state' => PaymentState::AwaitingCustomer,
                    'snap_token' => $snap['snap_token'],
                    'checkout_url' => $snap['redirect_url'],
                    'expires_at' => $claimed['expires_at'],
                    'last_error_code' => null,
                    'last_error_message' => null,
                ])->save();
            }

            return $fresh;
        });
    }
}
