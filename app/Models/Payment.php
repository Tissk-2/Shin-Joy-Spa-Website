<?php

namespace App\Models;

use App\Enums\PaymentState;
use App\Support\Scheduling\UsesUtcScheduleTimestamps;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use UsesUtcScheduleTimestamps;

    private const UTC_INSTANTS = ['expires_at', 'paid_at'];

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
            'booking_id' => 'integer',
            'amount_idr' => 'integer',
            'state' => PaymentState::class,
            'expires_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class)->orderBy('id');
    }
}
