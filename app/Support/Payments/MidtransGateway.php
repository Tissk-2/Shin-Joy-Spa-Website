<?php

namespace App\Support\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PricingBasis;
use App\Models\Booking;
use App\Models\Payment;
use App\Support\CustomerIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class MidtransGateway implements PaymentGateway
{
    private const PERMANENT_HTTP_STATUSES = [400, 401, 403, 404, 422];

    public function createSnapTransaction(Booking $booking, Payment $payment, CarbonImmutable $expiresAt): array
    {
        $now = CarbonImmutable::now('UTC');
        $secondsRemaining = max(0, $expiresAt->getTimestamp() - $now->getTimestamp());
        $durationMinutes = max(1, (int) ceil($secondsRemaining / 60));

        $enabledPayments = array_values(array_filter(
            (array) config('services.midtrans.enabled_payments', ['other_qris']),
            static fn (mixed $item): bool => is_string($item) && trim($item) !== '',
        ));
        if ($enabledPayments === []) {
            $enabledPayments = ['other_qris'];
        }

        $payload = [
            'transaction_details' => [
                'order_id' => $payment->provider_order_id,
                'gross_amount' => (int) $payment->amount_idr,
            ],
            'enabled_payments' => $enabledPayments,
            'expiry' => [
                'start_time' => $now->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s O'),
                'unit' => 'minutes',
                'duration' => $durationMinutes,
            ],
            'callbacks' => [
                'finish' => rtrim((string) config('app.url'), '/').route('bookings.show', $booking->reference, false),
            ],
            'customer_details' => $this->customerDetails($booking),
            'item_details' => $this->itemDetails($booking, $payment),
        ];

        $response = $this->send(
            fn (PendingRequest $client): Response => $client->post($this->snapEndpoint(), $payload),
        );

        $status = $response->status();
        if (in_array($status, self::PERMANENT_HTTP_STATUSES, true)) {
            throw new MidtransGatewayException(
                permanent: true,
                httpStatus: $status,
                errorCode: 'midtrans_http_'.$status,
                safeDetail: "Midtrans Snap rejected request with HTTP {$status}.",
            );
        }

        if ($status < 200 || $status >= 300) {
            throw new MidtransGatewayException(
                permanent: false,
                httpStatus: $status,
                errorCode: 'midtrans_http_'.$status,
                safeDetail: "Midtrans Snap request failed with HTTP {$status}.",
            );
        }

        $body = $response->json();
        $token = is_array($body) ? ($body['token'] ?? null) : null;
        $redirectUrl = is_array($body) ? ($body['redirect_url'] ?? null) : null;

        if (! is_string($token) || trim($token) === '' || ! is_string($redirectUrl) || trim($redirectUrl) === '') {
            throw new MidtransGatewayException(
                permanent: false,
                httpStatus: $status,
                errorCode: 'midtrans_invalid_response',
                safeDetail: 'Midtrans Snap response missing token or redirect URL.',
            );
        }

        return [
            'snap_token' => $token,
            'redirect_url' => $redirectUrl,
        ];
    }

    public function verifySignature(array $payload): bool
    {
        $serverKey = config('services.midtrans.server_key');
        if (! is_string($serverKey) || trim($serverKey) === '') {
            return false;
        }

        $orderId = $payload['order_id'] ?? null;
        $statusCode = $payload['status_code'] ?? null;
        $grossAmount = $payload['gross_amount'] ?? null;
        $signatureKey = $payload['signature_key'] ?? null;

        if (
            ! is_string($orderId) || $orderId === ''
            || ! is_string($statusCode) || $statusCode === ''
            || ! is_string($grossAmount) || $grossAmount === ''
            || ! is_string($signatureKey) || preg_match('/\A[0-9a-f]{128}\z/i', $signatureKey) !== 1
        ) {
            return false;
        }

        $expected = hash('sha512', $orderId.$statusCode.$grossAmount.trim($serverKey));

        return hash_equals($expected, strtolower($signatureKey));
    }

    public function fetchStatus(string $orderId): array
    {
        $url = $this->coreBaseUrl().'/'.rawurlencode($orderId).'/status';

        $response = $this->send(
            fn (PendingRequest $client): Response => $client->get($url),
        );

        $status = $response->status();
        if (in_array($status, [400, 401, 403, 404], true)) {
            throw new MidtransGatewayException(
                permanent: true,
                httpStatus: $status,
                errorCode: 'midtrans_http_'.$status,
                safeDetail: "Midtrans status lookup failed with HTTP {$status}.",
            );
        }

        if ($status < 200 || $status >= 300) {
            throw new MidtransGatewayException(
                permanent: false,
                httpStatus: $status,
                errorCode: 'midtrans_http_'.$status,
                safeDetail: "Midtrans status lookup failed with HTTP {$status}.",
            );
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new MidtransGatewayException(
                permanent: false,
                httpStatus: $status,
                errorCode: 'midtrans_invalid_response',
                safeDetail: 'Midtrans status response was not valid JSON.',
            );
        }

        return $body;
    }

    public function expireTransaction(string $orderId): void
    {
        $url = $this->coreBaseUrl().'/'.rawurlencode($orderId).'/expire';

        $response = $this->send(
            fn (PendingRequest $client): Response => $client->post($url),
        );

        $status = $response->status();
        if (in_array($status, [404, 412], true)) {
            return;
        }

        if ($status >= 200 && $status < 300) {
            $body = $response->json();
            $bodyStatus = is_array($body) && isset($body['status_code']) ? (string) $body['status_code'] : null;

            if ($bodyStatus === null || in_array($bodyStatus, ['200', '201', '404', '407', '412'], true)) {
                return;
            }

            if (in_array($bodyStatus, ['401', '403'], true)) {
                throw new MidtransGatewayException(
                    permanent: true,
                    httpStatus: $status,
                    errorCode: 'midtrans_status_'.$bodyStatus,
                    safeDetail: "Midtrans expire rejected with status {$bodyStatus}.",
                );
            }

            throw new MidtransGatewayException(
                permanent: false,
                httpStatus: $status,
                errorCode: 'midtrans_status_'.$bodyStatus,
                safeDetail: "Midtrans expire failed with status {$bodyStatus}.",
            );
        }

        if (in_array($status, [400, 401, 403], true)) {
            throw new MidtransGatewayException(
                permanent: true,
                httpStatus: $status,
                errorCode: 'midtrans_http_'.$status,
                safeDetail: "Midtrans expire rejected with HTTP {$status}.",
            );
        }

        throw new MidtransGatewayException(
            permanent: false,
            httpStatus: $status,
            errorCode: 'midtrans_http_'.$status,
            safeDetail: "Midtrans expire failed with HTTP {$status}.",
        );
    }

    public function refundTransaction(string $orderId, string $refundKey, int $amountIdr, string $reason): array
    {
        $url = $this->coreBaseUrl().'/'.rawurlencode($orderId).'/refund';
        $cleanReason = trim($reason);

        $response = $this->send(
            fn (PendingRequest $client): Response => $client->post($url, [
                'refund_key' => $refundKey,
                'amount' => $amountIdr,
                'reason' => mb_substr($cleanReason !== '' ? $cleanReason : 'Booking cancelled', 0, 255),
            ]),
        );

        $status = $response->status();
        if (in_array($status, [401, 403], true)) {
            throw new MidtransGatewayException(
                permanent: true,
                httpStatus: $status,
                errorCode: 'midtrans_http_'.$status,
                safeDetail: "Midtrans refund unauthorized with HTTP {$status}.",
            );
        }

        if ($status === 408 || $status === 429 || $status >= 500) {
            throw new MidtransGatewayException(
                permanent: false,
                httpStatus: $status,
                errorCode: 'midtrans_http_'.$status,
                safeDetail: "Midtrans refund temporary failure with HTTP {$status}.",
            );
        }

        $body = $response->json();
        $bodyStatus = is_array($body) && isset($body['status_code']) ? (string) $body['status_code'] : null;
        $rawMessage = is_array($body) && is_string($body['status_message'] ?? null) ? trim($body['status_message']) : '';
        $safeMessage = $rawMessage !== '' ? mb_substr($rawMessage, 0, 255) : "HTTP {$status}";

        if ($status >= 200 && $status < 300) {
            if (! is_array($body)) {
                throw new MidtransGatewayException(
                    permanent: false,
                    httpStatus: $status,
                    errorCode: 'midtrans_invalid_response',
                    safeDetail: 'Midtrans refund response was not valid JSON.',
                );
            }

            if ($bodyStatus === null || in_array($bodyStatus, ['200', '201'], true)) {
                return [
                    'accepted' => true,
                    'status_code' => $bodyStatus ?? (string) $status,
                    'message' => $safeMessage,
                ];
            }

            if (in_array($bodyStatus, ['401', '403'], true)) {
                throw new MidtransGatewayException(
                    permanent: true,
                    httpStatus: $status,
                    errorCode: 'midtrans_status_'.$bodyStatus,
                    safeDetail: "Midtrans refund unauthorized with status {$bodyStatus}.",
                );
            }

            if (str_starts_with($bodyStatus, '5')) {
                throw new MidtransGatewayException(
                    permanent: false,
                    httpStatus: $status,
                    errorCode: 'midtrans_status_'.$bodyStatus,
                    safeDetail: "Midtrans refund temporary failure with status {$bodyStatus}.",
                );
            }

            return [
                'accepted' => false,
                'status_code' => $bodyStatus,
                'message' => $safeMessage,
            ];
        }

        if (in_array($status, [400, 404, 412, 422], true)) {
            return [
                'accepted' => false,
                'status_code' => $bodyStatus ?? (string) $status,
                'message' => $safeMessage,
            ];
        }

        throw new MidtransGatewayException(
            permanent: false,
            httpStatus: $status,
            errorCode: 'midtrans_http_'.$status,
            safeDetail: "Midtrans refund failed with HTTP {$status}.",
        );
    }

    /**
     * @param  callable(PendingRequest): Response  $callback
     */
    private function send(callable $callback): Response
    {
        $client = $this->client();

        try {
            return $callback($client);
        } catch (ConnectionException) {
            throw new MidtransGatewayException(
                permanent: false,
                errorCode: 'midtrans_connection_error',
                safeDetail: 'Midtrans connection failed.',
            );
        }
    }

    private function client(): PendingRequest
    {
        $serverKey = config('services.midtrans.server_key');
        if (! is_string($serverKey) || trim($serverKey) === '') {
            throw new MidtransGatewayException(
                permanent: true,
                errorCode: 'midtrans_not_configured',
                safeDetail: 'Midtrans server key is not configured.',
            );
        }

        $request = Http::connectTimeout(3)
            ->timeout(15)
            ->acceptJson()
            ->asJson()
            ->withBasicAuth(trim($serverKey), '');

        $caBundle = config('services.midtrans.ca_bundle');
        if (is_string($caBundle) && trim($caBundle) !== '') {
            $request = $request->withOptions(['verify' => trim($caBundle)]);
        }

        return $request;
    }

    /**
     * @return array<string, string>
     */
    private function customerDetails(Booking $booking): array
    {
        $name = CustomerIdentity::name((string) ($booking->customer_name ?? ''));
        $details = [
            'first_name' => mb_substr($name !== '' ? $name : 'Guest', 0, 50),
        ];

        $email = is_string($booking->customer_email) ? trim($booking->customer_email) : '';
        if ($email !== '') {
            $details['email'] = mb_substr($email, 0, 255);
        }

        $phone = CustomerIdentity::phone((string) ($booking->customer_phone ?? ''));
        if ($phone !== '') {
            $details['phone'] = mb_substr($phone, 0, 32);
        }

        return $details;
    }

    /**
     * @return list<array{id: string, price: int, quantity: int, name: string}>
     */
    private function itemDetails(Booking $booking, Payment $payment): array
    {
        $amountIdr = (int) $payment->amount_idr;
        $qty = $booking->pricing_basis === PricingBasis::PerPerson
            ? max(1, (int) $booking->guests)
            : 1;
        $basePrice = (int) $booking->base_price_idr;
        $extPrice = (int) ($booking->extension_price_idr ?? 0);
        $hasExtension = $booking->extension_choice_code !== null && $extPrice > 0;
        $baseTotal = $basePrice * $qty;
        $extTotal = $hasExtension ? $extPrice * $qty : 0;

        $packageName = mb_substr(($booking->package_name_en ?: $booking->package_name_id) ?: 'Spa Treatment', 0, 50);

        if ($basePrice > 0 && ($baseTotal + $extTotal === $amountIdr)) {
            $items = [[
                'id' => mb_substr((string) ($booking->base_choice_code ?: 'treatment'), 0, 50),
                'price' => $basePrice,
                'quantity' => $qty,
                'name' => $packageName,
            ]];

            if ($hasExtension) {
                $extName = mb_substr(($booking->extension_name_en ?: $booking->extension_name_id) ?: 'Treatment Extension', 0, 50);
                $items[] = [
                    'id' => mb_substr((string) $booking->extension_choice_code, 0, 50),
                    'price' => $extPrice,
                    'quantity' => $qty,
                    'name' => $extName,
                ];
            }

            return $items;
        }

        return [[
            'id' => 'booking',
            'price' => $amountIdr,
            'quantity' => 1,
            'name' => $packageName,
        ]];
    }

    private function snapEndpoint(): string
    {
        if (app()->environment('testing')) {
            $override = env('MIDTRANS_SNAP_BASE_URL');
            if (is_string($override) && trim($override) !== '') {
                return rtrim(trim($override), '/').'/snap/v1/transactions';
            }
        }

        return config('services.midtrans.is_production') === true
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }

    private function coreBaseUrl(): string
    {
        if (app()->environment('testing')) {
            $override = env('MIDTRANS_API_BASE_URL');
            if (is_string($override) && trim($override) !== '') {
                return rtrim(trim($override), '/').'/v2';
            }
        }

        return config('services.midtrans.is_production') === true
            ? 'https://api.midtrans.com/v2'
            : 'https://api.sandbox.midtrans.com/v2';
    }
}
