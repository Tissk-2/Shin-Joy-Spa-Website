<?php

namespace Tests\Feature\Auth;

use App\Models\Service;
use App\Models\User;
use Database\Seeders\ServiceCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BookingAuthContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ServiceCatalogSeeder::class);
    }

    public function test_login_and_registration_resolve_both_published_packages_from_the_safe_intended_url(): void
    {
        foreach ([
            'nezuko' => ['nameId' => 'Nezuko', 'nameEn' => 'Nezuko', 'startingPriceIdr' => 199000],
            'nezuko-vip' => ['nameId' => 'Nezuko VIP', 'nameEn' => 'Nezuko VIP', 'startingPriceIdr' => 299000],
        ] as $slug => $catalogData) {
            $this->post('/booking/handoff', [
                'intent' => 'login',
                'service' => $slug,
                'name' => 'Forged treatment',
                'starting_price' => 1,
            ])->assertRedirect('/login');

            foreach (['login', 'register'] as $page) {
                $this->get('/'.$page)
                    ->assertOk()
                    ->assertInertia(fn (Assert $inertia) => $inertia
                        ->component('auth/'.ucfirst($page))
                        ->where('bookingContext.hasBookingIntent', true)
                        ->where('bookingContext.slug', $slug)
                        ->where('bookingContext.nameId', $catalogData['nameId'])
                        ->where('bookingContext.nameEn', $catalogData['nameEn'])
                        ->where('bookingContext.startingPriceIdr', $catalogData['startingPriceIdr'])
                        ->where('bookingContext.returnUrl', '/booking?service='.$slug));
            }

            $this->assertSame('/booking?service='.$slug, session('url.intended'));
        }
    }

    public function test_verification_prompt_keeps_the_published_booking_context_without_consuming_the_redirect(): void
    {
        $user = User::factory()->unverified()->create();
        $intended = 'http://localhost/booking?service=nezuko-vip&name=Forged&starting_price=1';

        $this->actingAs($user)
            ->withSession(['url.intended' => $intended])
            ->get('/verify-email')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/VerifyEmail')
                ->where('bookingContext.hasBookingIntent', true)
                ->where('bookingContext.slug', 'nezuko-vip')
                ->where('bookingContext.nameId', 'Nezuko VIP')
                ->where('bookingContext.nameEn', 'Nezuko VIP')
                ->where('bookingContext.startingPriceIdr', 299000)
                ->where('bookingContext.returnUrl', '/booking?service=nezuko-vip'));

        $this->assertSame($intended, session('url.intended'));
    }

    public function test_forgot_password_preserves_the_published_booking_context_without_consuming_the_redirect(): void
    {
        $intended = '/booking?service=nezuko&mode=regular&duration=90&date=2099-09-06&time=14%3A00';

        $this->withSession(['url.intended' => $intended])
            ->get('/forgot-password')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/ForgotPassword')
                ->where('bookingContext.hasBookingIntent', true)
                ->where('bookingContext.slug', 'nezuko')
                ->where('bookingContext.time', '14:00')
                ->where('bookingContext.returnUrl', $intended));

        $this->assertSame($intended, session('url.intended'));
    }

    public function test_unpublished_or_invalid_booking_context_is_omitted_gracefully(): void
    {
        Service::query()->where('slug', 'nezuko')->update(['published_at' => null]);

        foreach ([
            '/booking?service=nezuko',
            '/booking?service=missing-treatment',
            '/booking?service[]=nezuko',
        ] as $bookingUrl) {
            $this->withSession(['url.intended' => $bookingUrl])
                ->get('/login')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('auth/Login')
                    ->where('bookingContext', null));
        }
    }

    public function test_ordinary_login_stays_generic_without_a_booking_intent(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/Login')
                ->where('bookingContext', null));
    }
}
