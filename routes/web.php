<?php

use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\BookingAvailabilityController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\Settings\ProfileController;
use App\Models\User;
use App\Support\CustomerIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::get('/services', [ServiceController::class, 'index'])->name('services.index');

Route::get('/booking', [BookingController::class, 'create'])
    ->name('booking');

Route::post('/booking/handoff', [BookingController::class, 'handoff'])
    ->middleware('throttle:booking-availability')
    ->name('booking.handoff');

Route::get('/booking/availability', BookingAvailabilityController::class)
    ->middleware('throttle:booking-availability')
    ->name('booking.availability');

Route::get('/booking/availability/month', [BookingAvailabilityController::class, 'month'])
    ->middleware('throttle:booking-availability')
    ->name('booking.availability.month');

Route::get('/bookings', [BookingController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('bookings.index');

Route::post('/bookings', [BookingController::class, 'store'])
    ->middleware(['auth', 'verified', 'throttle:booking-store'])
    ->name('bookings.store');

Route::get('/bookings/{reference}', [BookingController::class, 'show'])
    ->middleware(['auth', 'verified'])
    ->name('bookings.show');

Route::post('/bookings/{reference}/payment/retry', [BookingController::class, 'retryPayment'])
    ->middleware(['auth', 'verified', 'throttle:booking-store'])
    ->name('bookings.payment.retry');

Route::post('/bookings/{reference}/cancel', [BookingController::class, 'cancel'])
    ->middleware(['auth', 'verified', 'throttle:booking-store'])
    ->name('bookings.cancel');

Route::redirect('/about', '/#about');

Route::post('/locale', function (Request $request) {
    $validated = $request->validate([
        'locale' => ['required', Rule::in(['id', 'en'])],
    ]);

    $request->session()->put('locale', $validated['locale']);
    $request->session()->keep(['status']);

    return back(status: 303);
})->name('locale.update');

Route::get('/profile', [ProfileController::class, 'show'])
    ->middleware(['auth', 'verified'])
    ->name('profile');

if (app()->environment('testing')) {
    Route::get('/__testing/verification-link', function (Request $request) {
        $validated = $request->validate(['email' => ['required', 'email']]);
        $user = User::query()
            ->where('email', CustomerIdentity::email($validated['email']))
            ->firstOrFail();

        return response()->json(['url' => URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        )]);
    })->middleware('throttle:10,1')->name('testing.verification-link');

    Route::get('/__testing/reset-link', function (Request $request) {
        $validated = $request->validate(['email' => ['required', 'email']]);
        $user = User::query()
            ->where('email', CustomerIdentity::email($validated['email']))
            ->firstOrFail();
        $token = Password::broker()->createToken($user);

        return response()->json([
            'url' => url('/reset-password/'.$token).'?email='.urlencode($user->email),
        ]);
    })->middleware('throttle:10,1')->name('testing.reset-link');
}

require __DIR__.'/settings.php';
require __DIR__.'/admin.php';

Route::middleware('auth')->group(function (): void {
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:verification-verify'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:verification-send')
        ->name('verification.send');
});
