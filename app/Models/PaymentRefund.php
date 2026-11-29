<?php

namespace App\Models;

use App\Enums\RefundState;
use App\Support\Scheduling\UsesUtcScheduleTimestamps;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    use UsesUtcScheduleTimestamps;

    private const UTC_INSTANTS = ['refunded_at'];

    protected $guarded = ['*'];

    public function setAttribute($key, $value)
    {
        if ($value instanceof DateTimeInterface && in_array($key, self::UTC_INSTANTS, true)) {
            $value = CarbonImmutable::instance($value)->utc();
        }

        return parent::setAttribute($key, $value);
    }

    protected function casts(): array
    {
        return [
            'payment_id' => 'integer',
            'booking_id' => 'integer',
            'amount_idr' => 'integer',
            'state' => RefundState::class,
            'actor_user_id' => 'integer',
            'refunded_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
