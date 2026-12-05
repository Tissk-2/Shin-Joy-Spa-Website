<?php

namespace App\Support;

use App\Models\BookingSettings;
use App\Support\Scheduling\BookingSettingsInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class BookingReviewExpectation
{
    /** @var array<int, string> */
    private const ID_WEEKDAYS = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    /** @var array<int, string> */
    private const EN_WEEKDAYS = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ];

    /**
     * Summarize advisory review target and hours from BookingSettings without inventing defaults.
     *
     * @return array{
     *     targetMinutes: ?int,
     *     hoursLabel: ?string,
     *     withinHours: ?bool,
     *     nextOpenLabel: ?string,
     *     customerEmailsEnabled: bool
     * }
     */
    public static function current(string $locale = 'id', ?CarbonImmutable $now = null): array
    {
        $emailsEnabled = config('booking.customer_notices_enabled') === true;
        $empty = [
            'targetMinutes' => null,
            'hoursLabel' => null,
            'withinHours' => null,
            'nextOpenLabel' => null,
            'customerEmailsEnabled' => $emailsEnabled,
        ];

        if (! Schema::hasTable('booking_settings')) {
            return $empty;
        }

        $record = BookingSettings::query()->find(1);
        if (! $record) {
            return $empty;
        }

        try {
            $settings = (new BookingSettingsInput)->persisted($record);
        } catch (ValidationException) {
            return $empty;
        }

        $isId = $locale !== 'en';
        $jakarta = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('Asia/Jakarta');
        $todayIso = $jakarta->dayOfWeekIso;
        $minuteOfDay = $jakarta->hour * 60 + $jakarta->minute;

        /** @var list<array{weekday: int, start_minute: int, end_minute: int}> $intervals */
        $intervals = $settings['review_intervals'];
        $todayIntervals = array_values(array_filter(
            $intervals,
            static fn (array $row): bool => $row['weekday'] === $todayIso,
        ));

        $withinHours = false;
        foreach ($todayIntervals as $row) {
            if ($row['start_minute'] <= $minuteOfDay && $minuteOfDay < $row['end_minute']) {
                $withinHours = true;
                break;
            }
        }

        $hoursLabel = $todayIntervals !== []
            ? implode(', ', array_map(
                static fn (array $row): string => self::formatMinute($row['start_minute'], $isId).'–'.self::formatMinute($row['end_minute'], $isId),
                $todayIntervals,
            )).' WIB'
            : null;

        $nextOpenLabel = $withinHours ? null : self::nextOpen($intervals, $jakarta, $minuteOfDay, $isId);

        return [
            'targetMinutes' => $settings['review_target_minutes'],
            'hoursLabel' => $hoursLabel,
            'withinHours' => $withinHours,
            'nextOpenLabel' => $nextOpenLabel,
            'customerEmailsEnabled' => $emailsEnabled,
        ];
    }

    /**
     * @param  list<array{weekday: int, start_minute: int, end_minute: int}>  $intervals
     */
    private static function nextOpen(array $intervals, CarbonImmutable $jakarta, int $minuteOfDay, bool $isId): ?string
    {
        for ($offset = 0; $offset <= 7; $offset++) {
            $day = $jakarta->addDays($offset);
            $weekday = $day->dayOfWeekIso;

            foreach ($intervals as $row) {
                if ($row['weekday'] !== $weekday) {
                    continue;
                }
                if ($offset === 0 && $row['start_minute'] <= $minuteOfDay) {
                    continue;
                }

                $time = self::formatMinute($row['start_minute'], $isId).' WIB';

                if ($offset === 0) {
                    return $isId ? "hari ini pukul {$time}" : "today at {$time}";
                }
                if ($offset === 1) {
                    return $isId ? "besok pukul {$time}" : "tomorrow at {$time}";
                }

                $dayName = $isId ? self::ID_WEEKDAYS[$weekday] : self::EN_WEEKDAYS[$weekday];

                return $isId ? "{$dayName} pukul {$time}" : "{$dayName} at {$time}";
            }
        }

        return null;
    }

    private static function formatMinute(int $minute, bool $isId): string
    {
        $sep = $isId ? '.' : ':';

        return sprintf('%02d%s%02d', intdiv($minute, 60), $sep, $minute % 60);
    }
}
