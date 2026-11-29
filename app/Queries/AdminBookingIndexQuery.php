<?php

namespace App\Queries;

use App\Enums\BookingStatus;
use App\Enums\RefundState;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;

final class AdminBookingIndexQuery
{
    /**
     * @param  array{scope: string, status: ?string, q: string, dateFrom: ?string, dateTo: ?string, refund_due: bool}  $filters
     * @return LengthAwarePaginator<int, Booking>
     */
    public function paginate(array $filters, CarbonImmutable $now): LengthAwarePaginator
    {
        $query = Booking::query();

        $relations = array_values(array_filter([
            Schema::hasTable('payments') ? 'payments' : null,
            Schema::hasTable('payment_refunds') ? 'refunds' : null,
        ]));
        if ($relations !== []) {
            $query->with($relations);
        }

        $this->applyScope($query, $filters['scope'], $now);
        $this->applySearch($query, $filters['q']);

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        if (($filters['refund_due'] ?? false) && Schema::hasTable('payment_refunds')) {
            $query->whereHas('refunds', fn (Builder $refunds): Builder => $refunds->whereIn('state', [
                RefundState::RefundDue->value,
                RefundState::Failed->value,
            ]));
        }

        if ($filters['dateFrom'] !== null) {
            $query->whereDate('appointment_date', '>=', $filters['dateFrom']);
        }

        if ($filters['dateTo'] !== null) {
            $query->whereDate('appointment_date', '<=', $filters['dateTo']);
        }

        // The response queue is first come, first served; every other tab is by appointment.
        if ($filters['scope'] === 'pending') {
            $query->orderBy('created_at')->orderBy('id');
        } else {
            $direction = in_array($filters['scope'], ['upcoming', 'today'], true) ? 'asc' : 'desc';
            $query->orderBy('appointment_date', $direction)
                ->orderBy('appointment_time', $direction)
                ->orderBy('id', $direction);
        }

        return $query
            ->paginate(20)
            ->appends(array_filter(
                $filters,
                fn ($value): bool => $value !== null && $value !== '' && $value !== false,
            ));
    }

    /**
     * One count per tab, before search and filters.
     *
     * @return array{upcoming: int, pending: int, today: int, past: int, all: int}
     */
    public function counts(CarbonImmutable $now): array
    {
        $counts = [];
        foreach (['upcoming', 'pending', 'today', 'past', 'all'] as $scope) {
            $query = Booking::query();
            $this->applyScope($query, $scope, $now);
            $counts[$scope] = $query->count();
        }

        return $counts;
    }

    private function applyScope(Builder $query, string $scope, CarbonImmutable $now): void
    {
        if ($scope === 'all') {
            return;
        }

        if ($scope === 'pending') {
            $query->where('status', BookingStatus::Pending->value);

            return;
        }

        // Like the Today page: the day's appointments, without cancelled or unpaid checkout holds.
        if ($scope === 'today') {
            $query->whereDate('appointment_date', $now->toDateString())
                ->whereNotIn('status', [BookingStatus::Cancelled->value, BookingStatus::AwaitingPayment->value]);

            return;
        }

        $date = $now->toDateString();
        $time = $now->format('H:i');
        $nowUtc = $now->utc()->format('Y-m-d H:i:s');

        // Unpaid online checkouts hold a room but are not appointments yet; they
        // appear only under scope=all (with the status filter) until they settle.
        if ($scope === 'upcoming') {
            $query->whereNotIn('status', [BookingStatus::Cancelled->value, BookingStatus::AwaitingPayment->value]);
        }

        $query->where(function (Builder $nested) use ($scope, $date, $time, $nowUtc): void {
            if ($scope === 'upcoming') {
                $nested->where(function (Builder $tracked) use ($nowUtc): void {
                    $tracked->whereNotNull('treatment_ends_at')
                        ->where('treatment_ends_at', '>', $nowUtc);
                })->orWhere(function (Builder $legacy) use ($date, $time): void {
                    $legacy->whereNull('treatment_ends_at')
                        ->where(function (Builder $byDate) use ($date, $time): void {
                            $byDate->whereDate('appointment_date', '>', $date)
                                ->orWhere(function (Builder $today) use ($date, $time): void {
                                    $today->whereDate('appointment_date', $date)
                                        ->where('appointment_time', '>=', $time);
                                });
                        });
                });

                return;
            }

            $nested->where(function (Builder $tracked) use ($nowUtc): void {
                $tracked->whereNotNull('treatment_ends_at')
                    ->where('treatment_ends_at', '<=', $nowUtc);
            })->orWhere(function (Builder $legacy) use ($date, $time): void {
                $legacy->whereNull('treatment_ends_at')
                    ->where(function (Builder $byDate) use ($date, $time): void {
                        $byDate->whereDate('appointment_date', '<', $date)
                            ->orWhere(function (Builder $today) use ($date, $time): void {
                                $today->whereDate('appointment_date', $date)
                                    ->where('appointment_time', '<', $time);
                            });
                    });
            });
        });
    }

    private function applySearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $pattern = $this->escapedPattern($search);
        $query->where(function (Builder $nested) use ($pattern): void {
            foreach (['reference', 'customer_name', 'customer_email', 'customer_phone'] as $column) {
                $method = $column === 'reference' ? 'whereRaw' : 'orWhereRaw';
                $nested->{$method}("LOWER({$column}) LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }

    private function escapedPattern(string $value): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value));

        return "%{$escaped}%";
    }
}
