<?php

namespace App\Models;

use App\Support\Scheduling\UsesUtcScheduleTimestamps;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class PaymentWebhookEvent extends Model
{
    use UsesUtcScheduleTimestamps;

    private const UTC_INSTANTS = ['processed_at'];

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
            'payload' => 'array',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
