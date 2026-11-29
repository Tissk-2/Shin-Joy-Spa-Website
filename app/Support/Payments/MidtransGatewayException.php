<?php

namespace App\Support\Payments;

use RuntimeException;

/**
 * Sanitized carrier for Midtrans HTTP gateway failures.
 *
 * Never stores or logs server_key, Basic Auth headers, raw request/response
 * bodies, customer PII, or raw transport exception messages.
 */
class MidtransGatewayException extends RuntimeException
{
    public function __construct(
        private readonly bool $permanent,
        private readonly ?int $httpStatus = null,
        private readonly ?string $errorCode = null,
        private readonly string $safeDetail = 'Midtrans gateway request failed.',
    ) {
        parent::__construct('Midtrans gateway request failed.');
    }

    public function permanent(): bool
    {
        return $this->permanent;
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function safeDetail(): string
    {
        return $this->safeDetail;
    }
}
