<?php

namespace App\Http\Controllers;

use App\Actions\CreateBooking;
use App\Http\Requests\StoreBookingRequest;
use App\Models\Booking;
use App\Models\BookingSettings;
use App\Queries\PublicCatalogQuery;
use App\Support\BookingDraft;
use App\Support\BookingPresenter;
use App\Support\BookingSelectionResolver;
use App\Support\ServiceCatalogPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Response;

class BookingController extends Controller
{
    public function index(Request $request, BookingPresenter $presenter): Response
    {
        $groups = $presenter->groupedIndex(
            Booking::query()
                ->where('user_id', $request->user()->id)
                ->get()
        );

        return inertia('bookings/Index', $groups);
    }

    public function create(
        Request $request,
        PublicCatalogQuery $catalog,
        ServiceCatalogPresenter $presenter,
        BookingSelectionResolver $selectionResolver,
    ): Response {
        $services = $catalog->categories()->flatMap->services;
        $draft = BookingDraft::pull($request);

        $availabilityEnabled = config('booking.scheduling_enabled') === true;
        $bookingHorizonDays = null;
        if ($availabilityEnabled && Schema::hasTable('booking_settings')) {
            $configured = BookingSettings::query()->whereKey(1)->value('booking_horizon_days');
            if (is_numeric($configured) && (int) $configured >= 1 && (int) $configured <= 365) {
                $bookingHorizonDays = (int) $configured;
            }
        }

        return inertia('Booking', [
            'packages' => $services->map($presenter->package(...))->values(),
            // A draft kept from an expired session holds the choice made on the form itself.
            'selection' => $selectionResolver->resolve(
                $draft === null ? $request : Request::create('/booking', 'GET', $draft['selection']),
                $services,
            ),
            'draft' => $draft['details'] ?? null,
            'submissionKey' => (string) Str::uuid(),
            'availabilityEnabled' => $availabilityEnabled,
            'bookingHorizonDays' => $bookingHorizonDays,
        ]);
    }

    public function store(StoreBookingRequest $request, CreateBooking $createBooking): RedirectResponse
    {
        $booking = $createBooking($request->user(), $request->validatedBookingData());

        return redirect('/bookings/'.$booking->reference, 303);
    }

    public function show(Request $request, BookingPresenter $presenter, string $reference): Response
    {
        $booking = Booking::query()
            ->where('user_id', $request->user()->id)
            ->where('reference', $reference)
            ->firstOrFail();

        return inertia('bookings/Show', [
            'booking' => $presenter->detail($booking),
        ]);
    }
}
