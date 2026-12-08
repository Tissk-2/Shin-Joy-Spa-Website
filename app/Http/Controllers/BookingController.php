<?php

namespace App\Http\Controllers;

use App\Actions\CreateBooking;
use App\Actions\CustomerCancelBooking;
use App\Enums\BookingStatus;
use App\Http\Requests\StoreBookingRequest;
use App\Models\Booking;
use App\Models\BookingServiceStatus;
use App\Models\BookingSettings;
use App\Queries\PublicCatalogQuery;
use App\Support\ActionContext;
use App\Support\BookingDraft;
use App\Support\BookingPresenter;
use App\Support\BookingReviewExpectation;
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
        $user = $request->user();
        $accountState = $user === null
            ? 'guest'
            : ($user->hasVerifiedEmail() ? 'verified' : 'unverified');

        $bookingService = BookingServiceStatus::publicPayload();

        // Only pull a saved expired-session draft once the account is verified so personal notes
        // wait safely until the customer can actually submit.
        $draft = ! $bookingService['isPaused'] && $accountState === 'verified' ? BookingDraft::pull($request) : null;

        $availabilityEnabled = config('booking.scheduling_enabled') === true;
        $onlinePaymentsEnabled = config('booking.online_payments_enabled') === true && $availabilityEnabled;
        $bookingHorizonDays = null;
        if ($availabilityEnabled && Schema::hasTable('booking_settings')) {
            $configured = BookingSettings::query()->whereKey(1)->value('booking_horizon_days');
            if (is_numeric($configured) && (int) $configured >= 1 && (int) $configured <= 365) {
                $bookingHorizonDays = (int) $configured;
            }
        }

        $queryDraft = $draft === null
            ? $this->scheduleDraftFromInput($request, $onlinePaymentsEnabled)
            : null;

        return inertia('Booking', [
            'packages' => $services->map($presenter->package(...))->values(),
            // A draft kept from an expired session holds the choice made on the form itself.
            'selection' => $selectionResolver->resolve(
                $draft === null ? $request : Request::create('/booking', 'GET', $draft['selection']),
                $services,
            ),
            'draft' => $draft['details'] ?? $queryDraft,
            'submissionKey' => (string) Str::uuid(),
            'availabilityEnabled' => $availabilityEnabled,
            'bookingHorizonDays' => $bookingHorizonDays,
            'onlinePaymentsEnabled' => $onlinePaymentsEnabled,
            'customerEmailsEnabled' => config('booking.customer_notices_enabled') === true,
            'accountState' => $accountState,
            'bookingService' => $bookingService,
        ]);
    }

    /**
     * Save a guest's validated treatment and schedule choice into url.intended (no PII or notes)
     * and redirect them to sign in, register, or verify their email before confirming.
     */
    public function handoff(
        Request $request,
        PublicCatalogQuery $catalog,
        BookingSelectionResolver $selectionResolver,
    ): RedirectResponse {
        if (BookingServiceStatus::isPaused()) {
            return redirect()->route('booking', status: 303);
        }

        $services = $catalog->categories()->flatMap->services;
        $availabilityEnabled = config('booking.scheduling_enabled') === true;
        $onlinePaymentsEnabled = config('booking.online_payments_enabled') === true && $availabilityEnabled;

        $selectionInput = array_filter([
            'service' => is_string($request->input('service')) ? $request->input('service') : null,
            'mode' => is_string($request->input('mode')) ? $request->input('mode') : null,
            'duration' => is_scalar($request->input('duration')) ? (string) $request->input('duration') : null,
            'extension' => is_string($request->input('extension')) ? $request->input('extension') : null,
        ], static fn (?string $value): bool => $value !== null && $value !== '');

        $resolved = $selectionResolver->resolve(
            Request::create('/booking', 'GET', $selectionInput),
            $services,
        );
        $schedule = $this->scheduleDraftFromInput($request, $onlinePaymentsEnabled);

        $params = [];
        if ($resolved['service'] !== '') {
            $params['service'] = $resolved['service'];
        }
        if ($resolved['mode'] !== '') {
            $params['mode'] = $resolved['mode'];
        }
        if ($resolved['duration'] !== null) {
            $params['duration'] = (string) $resolved['duration'];
        }
        if ($resolved['extension'] !== '') {
            $params['extension'] = $resolved['extension'];
        }
        if ($schedule !== null) {
            if ($schedule['date'] !== null) {
                $params['date'] = $schedule['date'];
            }
            if ($schedule['time'] !== null) {
                $params['time'] = $schedule['time'];
            }
            if ($schedule['guests'] !== null) {
                $params['guests'] = (string) $schedule['guests'];
            }
            if (($schedule['payment_preference'] ?? null) === 'online') {
                $params['payment_preference'] = 'online';
            }
        }

        $target = route('booking', absolute: false).($params !== [] ? '?'.http_build_query($params) : '');
        $user = $request->user();

        if ($user !== null && $user->hasVerifiedEmail()) {
            $request->session()->forget('url.intended');

            return redirect($target, 303);
        }

        $request->session()->put('url.intended', $target);

        if ($user !== null) {
            $noticeParams = $request->input('intent') === 'change-email' ? ['change' => '1'] : [];

            return redirect()->route('verification.notice', $noticeParams, status: 303);
        }

        $intent = $request->input('intent') === 'login' ? 'login' : 'register';

        return redirect()->route($intent, status: 303);
    }

    public function store(StoreBookingRequest $request, CreateBooking $createBooking): RedirectResponse
    {
        $booking = $createBooking($request->user(), $request->validatedBookingData());

        return redirect('/bookings/'.$booking->reference, 303)
            ->with('bookingJustSubmitted', true);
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
            'justSubmitted' => (bool) $request->session()->get('bookingJustSubmitted', false),
            'reviewExpectation' => BookingReviewExpectation::current(app()->getLocale()),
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

    /**
     * @return array{date: ?string, time: ?string, guests: ?int, notes: null, payment_preference?: string}|null
     */
    private function scheduleDraftFromInput(Request $request, bool $onlinePaymentsEnabled): ?array
    {
        $rawDate = $request->input('date');
        $date = null;
        if (is_string($rawDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) === 1) {
            [$year, $month, $day] = array_map('intval', explode('-', $rawDate));
            if (checkdate($month, $day, $year)) {
                $date = $rawDate;
            }
        }

        $rawTime = $request->input('time');
        $time = is_string($rawTime) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $rawTime) === 1
            ? $rawTime
            : null;

        $guestsValue = filter_var(
            $request->input('guests'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 4]],
        );
        $guests = $guestsValue === false ? null : $guestsValue;

        $rawPayment = $request->input('payment_preference');
        $paymentPreference = $onlinePaymentsEnabled && $rawPayment === 'online' ? 'online' : null;

        if ($date === null && $time === null && $guests === null && $paymentPreference === null) {
            return null;
        }

        $draft = [
            'date' => $date,
            'time' => $time,
            'guests' => $guests,
            'notes' => null,
        ];
        if ($paymentPreference !== null) {
            $draft['payment_preference'] = $paymentPreference;
        }

        return $draft;
    }
}
