<?php

namespace App\Enums;

enum RefundState: string
{
    case Requested = 'requested';
    case Refunded = 'refunded';
    case RefundDue = 'refund_due';
    case Failed = 'failed';

    public function isOpen(): bool
    {
        return in_array($this, [self::Requested, self::RefundDue], true);
    }

    public function requiresManualAction(): bool
    {
        return $this === self::RefundDue;
    }

    public function isTerminal(): bool
    {
        return $this === self::Refunded;
    }
}
