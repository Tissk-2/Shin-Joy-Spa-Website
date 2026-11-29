<?php

namespace App\Support;

use Illuminate\Support\Str;

final class CustomerIdentity
{
    public static function name(string $value): string
    {
        return Str::of($value)->squish()->toString();
    }

    public static function email(string $value): string
    {
        return Str::lower(trim($value));
    }

    public static function phone(string $value): string
    {
        $trimmed = trim($value);
        $prefix = str_starts_with($trimmed, '+') ? '+' : '';

        return $prefix.preg_replace('/\D+/', '', $trimmed);
    }

    /**
     * Normalized phone representations for matching Indonesian mobile formats (08..., 628..., +628...).
     *
     * @return list<string>
     */
    public static function phoneMatchCandidates(string $value): array
    {
        $normalized = self::phone($value);
        if ($normalized === '') {
            return [];
        }

        $candidates = [$normalized];
        if (str_starts_with($normalized, '+628') && strlen($normalized) >= 11) {
            $local = substr($normalized, 3);
            $candidates[] = '62'.$local;
            $candidates[] = '0'.$local;
        } elseif (str_starts_with($normalized, '628') && strlen($normalized) >= 10) {
            $local = substr($normalized, 2);
            $candidates[] = '+62'.$local;
            $candidates[] = '0'.$local;
        } elseif (str_starts_with($normalized, '08') && strlen($normalized) >= 9) {
            $local = substr($normalized, 1);
            $candidates[] = '+62'.$local;
            $candidates[] = '62'.$local;
        }

        return array_values(array_unique($candidates));
    }
}
