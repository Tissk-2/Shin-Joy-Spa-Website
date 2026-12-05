<?php

namespace App\Support;

use App\Enums\PricingBasis;
use App\Models\ServiceExtension;
use App\Models\ServiceVariant;
use App\Queries\PublicCatalogQuery;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class BookingAuthContextResolver
{
    public function __construct(
        private readonly PublicCatalogQuery $catalog,
        private readonly BookingPriceCalculator $priceCalculator = new BookingPriceCalculator,
    ) {}

    /**
     * @return array{
     *     hasBookingIntent: true,
     *     slug: ?string,
     *     nameId: ?string,
     *     nameEn: ?string,
     *     startingPriceIdr: ?int,
     *     mode: ?string,
     *     durationMinutes: ?int,
     *     totalDurationMinutes: ?int,
     *     extensionCode: ?string,
     *     date: ?string,
     *     time: ?string,
     *     guests: ?int,
     *     totalPriceIdr: ?int,
     *     pricingVerified: bool,
     *     returnUrl: string
     * }|null
     */
    public function resolve(Request $request): ?array
    {
        $intended = SafeIntendedPath::peek($request);

        if ($intended === null) {
            return null;
        }

        $path = parse_url($intended, PHP_URL_PATH);

        if (! is_string($path) || $path !== route('booking', absolute: false)) {
            return null;
        }

        $query = [];
        parse_str((string) parse_url($intended, PHP_URL_QUERY), $query);

        if (! array_key_exists('service', $query)) {
            return [
                'hasBookingIntent' => true,
                'slug' => null,
                'nameId' => null,
                'nameEn' => null,
                'startingPriceIdr' => null,
                'mode' => null,
                'durationMinutes' => null,
                'totalDurationMinutes' => null,
                'extensionCode' => null,
                'date' => null,
                'time' => null,
                'guests' => null,
                'totalPriceIdr' => null,
                'pricingVerified' => false,
                'returnUrl' => route('booking', absolute: false),
            ];
        }

        $slug = $query['service'];

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        try {
            $service = $this->catalog->findService($slug);
        } catch (ModelNotFoundException) {
            return null;
        }

        $startingPrice = $service->variants->min('price_idr');

        if (! is_numeric($startingPrice)) {
            return null;
        }

        $rawMode = is_string($query['mode'] ?? null) ? $query['mode'] : null;
        $rawDuration = is_string($query['duration'] ?? null) && preg_match('/^\d{1,3}$/', $query['duration']) === 1
            ? (int) $query['duration']
            : null;

        /** @var ?ServiceVariant $variant */
        $variant = ($rawMode !== null && $rawDuration !== null)
            ? $service->variants->first(
                static fn (ServiceVariant $candidate): bool => $candidate->is_active
                    && $candidate->published_at !== null
                    && $candidate->treatment_mode->value === $rawMode
                    && $candidate->duration_minutes === $rawDuration,
            )
            : null;

        $rawExtension = is_string($query['extension'] ?? null) ? $query['extension'] : null;
        /** @var ?ServiceExtension $extension */
        $extension = ($variant !== null && $rawExtension !== null && $rawExtension !== '')
            ? $service->extensions->first(
                static fn (ServiceExtension $candidate): bool => $candidate->is_active
                    && $candidate->published_at !== null
                    && $candidate->treatment_mode->value === $variant->treatment_mode->value
                    && $candidate->code === $rawExtension,
            )
            : null;

        $date = $this->validDate($query['date'] ?? null);
        $time = is_string($query['time'] ?? null) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $query['time']) === 1
            ? $query['time']
            : null;
        $guestsValue = filter_var(
            $query['guests'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 4]],
        );
        $guests = $guestsValue === false ? null : $guestsValue;

        $pricingVerified = $service->pricing_basis !== null;
        $effectiveGuests = $guests ?? max(1, (int) ($service->min_guests ?? 1));
        $totalDurationMinutes = $variant === null
            ? null
            : $variant->duration_minutes + ($extension?->duration_minutes ?? 0);
        $totalPriceIdr = null;

        if ($variant !== null) {
            $baseIdr = (int) $variant->price_idr;
            $extensionIdr = (int) ($extension?->price_idr ?? 0);
            if ($service->pricing_basis instanceof PricingBasis) {
                $minGuests = max(1, (int) ($service->min_guests ?? 1));
                $maxGuests = min(4, max($minGuests, (int) ($service->max_guests ?? 4)));
                $clampedGuests = min($maxGuests, max($minGuests, $effectiveGuests));
                try {
                    $totalPriceIdr = $this->priceCalculator->total(
                        $service->pricing_basis,
                        $baseIdr,
                        $extensionIdr,
                        $clampedGuests,
                        $minGuests,
                        $maxGuests,
                    );
                    $guests = $guests !== null ? $clampedGuests : null;
                } catch (InvalidArgumentException) {
                    $totalPriceIdr = $baseIdr + $extensionIdr;
                }
            } else {
                $totalPriceIdr = $baseIdr + $extensionIdr;
            }
        }

        $returnParams = ['service' => $service->slug];
        if ($variant !== null) {
            $returnParams['mode'] = $variant->treatment_mode->value;
            $returnParams['duration'] = (string) $variant->duration_minutes;
        }
        if ($extension !== null) {
            $returnParams['extension'] = $extension->code;
        }
        if ($date !== null) {
            $returnParams['date'] = $date;
        }
        if ($time !== null) {
            $returnParams['time'] = $time;
        }
        if ($guests !== null) {
            $returnParams['guests'] = (string) $guests;
        }

        return [
            'hasBookingIntent' => true,
            'slug' => $service->slug,
            'nameId' => $service->name_id,
            'nameEn' => $service->name_en,
            'startingPriceIdr' => (int) $startingPrice,
            'mode' => $variant?->treatment_mode->value,
            'durationMinutes' => $variant?->duration_minutes,
            'totalDurationMinutes' => $totalDurationMinutes,
            'extensionCode' => $extension?->code,
            'date' => $date,
            'time' => $time,
            'guests' => $guests,
            'totalPriceIdr' => $totalPriceIdr,
            'pricingVerified' => $pricingVerified,
            'returnUrl' => route('booking', absolute: false).'?'.http_build_query($returnParams),
        ];
    }

    private function validDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }
}
