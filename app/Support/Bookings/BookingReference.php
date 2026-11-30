<?php

namespace App\Support\Bookings;

use Closure;
use Illuminate\Database\QueryException;

final class BookingReference
{
    public const PREFIX = 'SJ-';

    // Excludes 0/O and 1/I/L so spoken and printed booking codes stay unambiguous.
    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public const CODE_LENGTH = 8;

    public const MAX_ATTEMPTS = 5;

    public static function generate(): string
    {
        $maxIndex = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $maxIndex)];
        }

        return self::PREFIX.$code;
    }

    public static function isUniqueConstraint(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        return in_array($sqlState, ['23000', '23505'], true)
            || str_contains($exception->getMessage(), 'UNIQUE constraint failed');
    }

    public static function isCollision(QueryException $exception): bool
    {
        if (! self::isUniqueConstraint($exception)) {
            return false;
        }

        $message = $exception->getMessage();

        return str_contains($message, 'bookings.reference')
            || str_contains($message, 'bookings_reference_unique');
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $run
     * @param  (Closure(QueryException): ?TReturn)|null  $resolveConflict
     * @return TReturn
     */
    public static function retryOnCollision(Closure $run, ?Closure $resolveConflict = null): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $run();
            } catch (QueryException $exception) {
                if ($resolveConflict !== null && self::isUniqueConstraint($exception)) {
                    $resolved = $resolveConflict($exception);

                    if ($resolved !== null) {
                        return $resolved;
                    }
                }

                if (! self::isCollision($exception) || $attempt >= self::MAX_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }
}
