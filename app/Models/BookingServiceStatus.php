<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class BookingServiceStatus extends Model
{
    public const SINGLETON_ID = 1;

    protected $table = 'booking_service_status';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'is_paused',
        'reason',
        'paused_at',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_paused' => 'boolean',
            'paused_at' => 'immutable_datetime',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public static function current(): ?self
    {
        if (! Schema::hasTable('booking_service_status')) {
            return null;
        }

        return self::query()
            ->with('updatedBy:id,name')
            ->whereKey(self::SINGLETON_ID)
            ->first();
    }

    public static function isPaused(): bool
    {
        if (! Schema::hasTable('booking_service_status')) {
            return false;
        }

        return (bool) self::query()
            ->whereKey(self::SINGLETON_ID)
            ->value('is_paused');
    }

    /**
     * @return array{isPaused: bool, reason: ?string, pausedAt: ?string}
     */
    public static function publicPayload(?self $status = null): array
    {
        $record = $status ?? self::current();
        $paused = $record?->is_paused === true;

        return [
            'isPaused' => $paused,
            'reason' => $paused ? $record->reason : null,
            'pausedAt' => $paused ? $record->paused_at?->toIso8601String() : null,
        ];
    }

    /**
     * @return array{isPaused: bool, reason: ?string, pausedAt: ?string, updatedByName: ?string}
     */
    public static function adminPayload(?self $status = null): array
    {
        $record = $status ?? self::current();
        $paused = $record?->is_paused === true;

        return [
            'isPaused' => $paused,
            'reason' => $paused ? $record->reason : null,
            'pausedAt' => $paused ? $record->paused_at?->toIso8601String() : null,
            'updatedByName' => $record?->updatedBy?->name,
        ];
    }
}
