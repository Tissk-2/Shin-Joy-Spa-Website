<?php

namespace App\Http\Controllers;

use App\Actions\CreateBooking;
use App\Actions\CustomerCancelBooking;
use App\Enums\BookingStatus;
use App\Http\Requests\StoreBookingRequest;
use App\Models\Booking;
use App\Models\BookingSettings;
use App\Queries\PublicCatalogQuery;
use App\Support\ActionContext;
use App\Support\BookingDraft;
use App\Support\BookingPresenter;
use App\Support\BookingSelectionResolver;
use App\Support\Payments\MidtransPaymentRecorder;
use App\Support\ServiceCatalogPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response;

class BookingController extends Controller
{
    public function index(Request $request, BookingPresenter $presenter): Response
    {
        $groups = $presenter->groupedIndex(
            Booking::query()
                ->where('user_id', $request->user()->id)
                ->with(['payments', 'refunds'])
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
        $onlinePaymentsEnabled = config('booking.online_payments_enabled') === true && $availabilityEnabled;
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
            'onlinePaymentsEnabled' => $onlinePaymentsEnabled,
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

        $onlinePaymentsEnabled = config('booking.online_payments_enabled') === true;

        // The Snap token is created on page load, outside every schedule lock, so the
        // popup can open at once; a gateway failure leaves a retryable payment behind.
        if ($onlinePaymentsEnabled
            && $booking->status === BookingStatus::AwaitingPayment
            && $booking->payment_preference === 'online'
            && $booking->payment_deadline_at !== null
            && $booking->payment_deadline_at->isFuture()) {
            try {
                app(MidtransPaymentRecorder::class)->ensureActiveSnapIntent($booking);
            } catch (ValidationException) {
                // The deadline passed while the page loaded; the expiry job cancels the checkout.
            }
        }

        $booking->loadMissing(['payments', 'refunds']);
        $clientKey = config('services.midtrans.client_key');

        return inertia('bookings/Show', [
            'booking' => $presenter->detail($booking),
            'midtrans' => $onlinePaymentsEnabled ? [
                'clientKey' => is_string($clientKey) && trim($clientKey) !== '' ? trim($clientKey) : null,
                'snapScriptUrl' => config('services.midtrans.is_production') === true
                    ? 'https://app.midtrans.com/snap/snap.js'
                    : 'https://app.sandbox.midtrans.com/snap/snap.js',
            ] : null,
        ]);
    }

    public function retryPayment(Request $request, string $reference): JsonResponse
    {
        abort_unless(config('booking.online_payments_enabled') === true, 404);

        $booking = Booking::query()
            ->where('user_id', $request->user()->id)
            ->where('reference', $reference)
            ->firstOrFail();

        $payment = app(MidtransPaymentRecorder::class)->ensureActiveSnapIntent($booking);

        if (! is_string($payment->snap_token) || trim($payment->snap_token) === '') {
            throw ValidationException::withMessages([
                'payment' => __('validation.booking.online_unavailable'),
            ]);
        }

        return response()->json([
            'snapToken' => $payment->snap_token,
            'checkoutUrl' => $payment->checkout_url,
            'expiresAt' => $payment->expires_at?->toIso8601String(),
        ]);
    }

    public function cancel(Request $request, CustomerCancelBooking $cancel, string $reference): RedirectResponse
    {
        $booking = Booking::query()
            ->where('user_id', $request->user()->id)
            ->where('reference', $reference)
            ->firstOrFail();

        $cancel(
            $request->user(),
            $booking,
            new ActionContext('website', $request->ip(), $request->userAgent()),
        );

        return redirect('/bookings/'.$booking->reference, 303);
    }
}
