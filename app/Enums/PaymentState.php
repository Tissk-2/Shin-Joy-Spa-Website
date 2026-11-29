<?php

namespace App\Enums;

enum PaymentState: string
{
    case PendingIntent = 'pending_intent';
    case AwaitingCustomer = 'awaiting_customer';
    case Paid = 'paid';
    case Expired = 'expired';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case LatePaidRefundNeeded = 'late_paid_refund_needed';

    public function isSettled(): bool
    {
        return in_array($this, [self::Paid, self::LatePaidRefundNeeded], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Paid,
            self::Expired,
            self::Cancelled,
            self::LatePaidRefundNeeded,
        ], true);
    }

    public function canAcquireSnapToken(): bool
    {
        return in_array($this, [
            self::PendingIntent,
            self::Failed,
            self::Expired,
        ], true);
    }
}
