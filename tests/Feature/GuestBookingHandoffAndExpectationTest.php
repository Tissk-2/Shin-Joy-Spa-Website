<?php

namespace Tests\Feature;

use App\Enums\PricingBasis;
use App\Models\Booking;
use App\Models\BookingSettings;
use App\Models\Service;
use App\Models\User;
use App\Support\BookingReviewExpectation;
use Carbon\CarbonImmutable;
use Database\Seeders\ServiceCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GuestBookingHandoffAndExpectationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ServiceCatalogSeeder::class);
    }

    public function test_guest_handoff_carries_treatment_and_schedule_through_registration_and_verification(): void
    {
        $service = Service::query()->where('slug', 'nezuko')->firstOrFail();
        $service->update([
            'pricing_basis' => PricingBasis::PerPerson,
            'min_guests' => 1,
            'max_guests' => 2,
        ]);

        $this->post('/booking/handoff', [
            'intent' => 'register',
            'service' => 'nezuko',
            'mode' => 'regular',
            'duration' => 90,
            'date' => '2099-09-06',
            'time' => '14:00',
            'guests' => 2,
            'notes' => 'Never leak personal notes into query string',
            'name' => 'Forged name',
        ])->assertRedirect(route('register', absolute: false));

        $intended = (string) session('url.intended');
        $this->assertSame('/booking?service=nezuko&mode=regular&duration=90&date=2099-09-06&time=14%3A00&guests=2', $intended);
        $this->assertStringNotContainsString('notes', $intended);

        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/Register')
                ->where('bookingContext.hasBookingIntent', true)
                ->where('bookingContext.slug', 'nezuko')
                ->where('bookingContext.mode', 'regular')
                ->where('bookingContext.durationMinutes', 90)
                ->where('bookingContext.totalDurationMinutes', 90)
                ->where('bookingContext.date', '2099-09-06')
                ->where('bookingContext.time', '14:00')
                ->where('bookingContext.guests', 2)
                ->where('bookingContext.totalPriceIdr', 530000)
                ->where('bookingContext.pricingVerified', true)
                ->where('bookingContext.returnUrl', $intended));

        $this->post('/register', [
            'name' => 'Sari Guest',
            'email' => 'sari-guest@example.com',
            'phone' => '081234567890',
            'password' => 'calmspa9',
            'password_confirmation' => 'calmspa9',
        ])->assertRedirect(route('verification.notice', absolute: false));

        $user = User::query()->where('email', 'sari-guest@example.com')->firstOrFail();
        $verifyUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        );

        $this->actingAs($user)->get($verifyUrl)->assertRedirect($intended);

        $this->actingAs($user)->get($intended)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Booking')
                ->where('accountState', 'verified')
                ->where('selection.service', 'nezuko')
                ->where('selection.mode', 'regular')
                ->where('selection.duration', 90)
                ->where('draft.date', '2099-09-06')
                ->where('draft.time', '14:00')
                ->where('draft.guests', 2)
                ->where('draft.notes', null));
    }

    public function test_bare_booking_intended_url_sets_generic_booking_intent_without_package_card(): void
    {
        $this->withSession(['url.intended' => '/booking'])
            ->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/Login')
                ->where('bookingContext.hasBookingIntent', true)
                ->where('bookingContext.slug', null)
                ->where('bookingContext.returnUrl', '/booking'));
    }

    public function test_verified_user_calling_handoff_returns_straight_to_canonical_booking_url(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/booking/handoff', [
                'service' => 'nezuko',
                'mode' => 'regular',
                'duration' => 60,
                'date' => '2099-09-10',
                'time' => '10:30',
                'guests' => 1,
            ])
            ->assertRedirect('/booking?service=nezuko&mode=regular&duration=60&date=2099-09-10&time=10%3A30&guests=1');

        $this->assertNull(session('url.intended'));
    }

    public function test_unverified_user_change_email_handoff_opens_email_editor_on_verify_page(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->post('/booking/handoff', [
                'intent' => 'change-email',
                'service' => 'nezuko',
                'mode' => 'regular',
                'duration' => 60,
                'date' => '2099-09-10',
                'time' => '10:30',
                'guests' => 1,
            ])
            ->assertStatus(303)
            ->assertRedirect(route('verification.notice', ['change' => '1'], absolute: false));

        $this->assertSame(
            '/booking?service=nezuko&mode=regular&duration=60&date=2099-09-10&time=10%3A30&guests=1',
            (string) session('url.intended'),
        );

        $this->actingAs($user)
            ->get('/verify-email?change=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/VerifyEmail')
                ->where('openEmailChange', true)
                ->where('bookingContext.slug', 'nezuko'));

        $this->actingAs($user)
            ->post('/booking/handoff', [
                'intent' => 'register',
                'service' => 'nezuko',
                'mode' => 'regular',
                'duration' => 60,
            ])
            ->assertStatus(303)
            ->assertRedirect(route('verification.notice', absolute: false));

        $this->actingAs($user)
            ->get('/verify-email')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/VerifyEmail')
                ->where('openEmailChange', false));
    }

    public function test_booking_page_exposes_customer_emails_enabled_flag(): void
    {
        config(['booking.customer_notices_enabled' => false]);
        $this->get('/booking')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Booking')
                ->where('customerEmailsEnabled', false));

        config(['booking.customer_notices_enabled' => true]);
        $this->get('/booking')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Booking')
                ->where('customerEmailsEnabled', true));
    }

    public function test_independent_guest_sessions_do_not_share_one_actor_availability_bucket(): void
    {
        config(['booking.scheduling_enabled' => false]);
        $url = '/booking/availability?service=nezuko&mode=regular&duration=60&date=2099-09-10&guests=1';
        $cookieName = (string) config('session.cookie');

        // Cookie-less callers fall back to the per-IP 30/min guest bucket (cannot bypass via fresh random sessions).
        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.9.1.2'])
                ->getJson($url)
                ->assertStatus(503);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.1.2'])
            ->getJson($url)
            ->assertStatus(429);

        // Establish two distinct real guest session cookies behind the same NAT/proxy IP.
        $firstResponse = $this->withServerVariables(['REMOTE_ADDR' => '10.9.1.1'])
            ->get('/booking')
            ->assertOk();
        $firstCookie = $firstResponse->getCookie($cookieName, false);
        $firstSessionId = $firstResponse->getCookie($cookieName, true)?->getValue();
        $this->assertNotNull($firstCookie);

        $secondResponse = $this->withServerVariables(['REMOTE_ADDR' => '10.9.1.1'])
            ->get('/booking')
            ->assertOk();
        $secondCookie = $secondResponse->getCookie($cookieName, false);
        $secondSessionId = $secondResponse->getCookie($cookieName, true)?->getValue();
        $this->assertNotNull($secondCookie);
        $this->assertNotSame($firstSessionId, $secondSessionId);

        for ($i = 0; $i < 30; $i++) {
            $this->withCredentials()
                ->withServerVariables(['REMOTE_ADDR' => '10.9.1.1'])
                ->withUnencryptedCookie($cookieName, (string) $firstCookie->getValue())
                ->getJson($url)
                ->assertStatus(503);
        }
        $this->withCredentials()
            ->withServerVariables(['REMOTE_ADDR' => '10.9.1.1'])
            ->withUnencryptedCookie($cookieName, (string) $firstCookie->getValue())
            ->getJson($url)
            ->assertStatus(429);

        // Second guest session on the same NAT/proxy IP gets its own 30/min session bucket.
        $this->withCredentials()
            ->withServerVariables(['REMOTE_ADDR' => '10.9.1.1'])
            ->withUnencryptedCookie($cookieName, (string) $secondCookie->getValue())
            ->getJson($url)
            ->assertStatus(503);

        // Forged/tampered session cookies cannot mint fresh buckets; they share the guest-IP bucket.
        $this->withCredentials()
            ->withServerVariables(['REMOTE_ADDR' => '10.9.1.2'])
            ->withUnencryptedCookie($cookieName, 'tampered-session-cookie-value')
            ->getJson($url)
            ->assertStatus(429);
    }

    public function test_store_flashes_just_submitted_once_and_passes_review_expectation(): void
    {
        config([
            'booking.scheduling_enabled' => false,
            'booking.customer_notices_enabled' => true,
        ]);
        BookingSettings::query()->create([
            'id' => 1,
            'review_intervals' => array_map(
                static fn (int $day): array => ['weekday' => $day, 'start_minute' => 540, 'end_minute' => 1260],
                range(1, 7),
            ),
            'review_target_minutes' => 60,
            'booking_horizon_days' => 60,
            'minimum_lead_minutes' => 120,
            'minimum_checkout_minutes' => 15,
            'version' => 1,
        ]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->post('/bookings', [
            'name' => 'Nadia',
            'phone' => '081234567890',
            'service' => 'nezuko',
            'mode' => 'regular',
            'duration' => 60,
            'extension' => '',
            'date' => CarbonImmutable::now('Asia/Jakarta')->addDays(3)->format('Y-m-d'),
            'time' => '10:30',
            'guests' => 1,
            'notes' => '',
            'payment_preference' => 'at_spa',
            'submission_key' => (string) Str::uuid(),
            'expected_total_price_idr' => 199000,
        ]);

        $booking = Booking::query()->firstOrFail();
        $response->assertRedirect('/bookings/'.$booking->reference);

        $this->actingAs($user)
            ->get('/bookings/'.$booking->reference)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('bookings/Show')
                ->where('justSubmitted', true)
                ->where('reviewExpectation.targetMinutes', 60)
                ->where('reviewExpectation.customerEmailsEnabled', true));

        $this->actingAs($user)
            ->get('/bookings/'.$booking->reference)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('bookings/Show')
                ->where('justSubmitted', false));
    }

    public function test_review_expectation_handles_in_hours_out_of_hours_and_missing_settings(): void
    {
        config(['booking.customer_notices_enabled' => false]);
        $missing = BookingReviewExpectation::current('id');
        $this->assertNull($missing['targetMinutes']);
        $this->assertNull($missing['withinHours']);
        $this->assertFalse($missing['customerEmailsEnabled']);

        BookingSettings::query()->create([
            'id' => 1,
            'review_intervals' => [
                ['weekday' => 1, 'start_minute' => 540, 'end_minute' => 1260],
                ['weekday' => 3, 'start_minute' => 600, 'end_minute' => 1200],
            ],
            'review_target_minutes' => 45,
            'booking_horizon_days' => 60,
            'minimum_lead_minutes' => 120,
            'minimum_checkout_minutes' => 15,
            'version' => 1,
        ]);

        // Monday 2026-12-07 10:30 WIB (inside review hours)
        $inHoursId = BookingReviewExpectation::current('id', CarbonImmutable::parse('2026-12-07 10:30:00', 'Asia/Jakarta'));
        $this->assertTrue($inHoursId['withinHours']);
        $this->assertSame(45, $inHoursId['targetMinutes']);
        $this->assertSame('09:00–21:00 WIB', $inHoursId['hoursLabel']);
        $this->assertNull($inHoursId['nextOpenLabel']);

        // Monday 2026-12-07 07:15 WIB (before opening today)
        $beforeOpenEn = BookingReviewExpectation::current('en', CarbonImmutable::parse('2026-12-07 07:15:00', 'Asia/Jakarta'));
        $this->assertFalse($beforeOpenEn['withinHours']);
        $this->assertSame('today at 09:00 WIB', $beforeOpenEn['nextOpenLabel']);

        // Monday 2026-12-07 22:00 WIB (next interval is Wednesday 10:00 WIB)
        $afterCloseId = BookingReviewExpectation::current('id', CarbonImmutable::parse('2026-12-07 22:00:00', 'Asia/Jakarta'));
        $this->assertFalse($afterCloseId['withinHours']);
        $this->assertSame('Rabu pukul 10:00 WIB', $afterCloseId['nextOpenLabel']);
    }
}
