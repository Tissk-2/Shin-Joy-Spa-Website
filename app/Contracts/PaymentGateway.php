<?php

namespace App\Contracts;

use App\Models\Booking;
use App\Models\Payment;
use Carbon\CarbonImmutable;

interface PaymentGateway
{
    /**
     * @return array{snap_token: string, redirect_url: string}
     */
    public function createSnapTransaction(Booking $booking, Payment $payment, CarbonImmutable $expiresAt): array;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool;

    /**
     * @return array<string, mixed>
     */
    public function fetchStatus(string $orderId): array;

    public function expireTransaction(string $orderId): void;

    /**
     * @return array{accepted: bool, status_code: ?string, message: string}
     */
    public function refundTransaction(string $orderId, string $refundKey, int $amountIdr, string $reason): array;
}
