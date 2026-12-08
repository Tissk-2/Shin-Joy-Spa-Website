<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingServiceStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\ServiceCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BookingServicePauseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-06 09:00:00', 'Asia/Jakarta'));
        $this->seed(ServiceCatalogSeeder::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_online_booking_is_open_by_default(): void
    {
        $customer = User::factory()->create();

        $this->actingAs($customer)
            ->get('/booking')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Booking')
                ->where('bookingService.isPaused', false)
                ->where('bookingService.reason', null)
                ->where('adminBookingService', null));

        $this->actingAs($customer)
            ->post('/bookings', $this->validBookingPayload())
            ->assertStatus(303);

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_owner_can_pause_update_note_and_resume_online_booking(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Owner Shin Joy']);

        $this->actingAs($owner)
            ->from('/admin')
            ->patch('/admin/booking-service-status', [
                'is_paused' => true,
                'reason' => "  Libur Lebaran.\nBuka kembali 15 April.  ",
            ])
            ->assertRedirect('/admin')
            ->assertStatus(303)
            ->assertSessionHas('status', __('admin.booking_service.paused'));

        $status = BookingServiceStatus::current();
        $this->assertNotNull($status);
        $this->assertTrue($status->is_paused);
        $this->assertSame("Libur Lebaran.\nBuka kembali 15 April.", $status->reason);
        $this->assertSame($owner->id, $status->updated_by_user_id);
        $originalPausedAt = $status->paused_at;
        $this->assertNotNull($originalPausedAt);

        // Editing the note while paused preserves the original paused_at timestamp.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-06 11:30:00', 'Asia/Jakarta'));

        $this->actingAs($owner)
            ->from('/admin')
            ->patch('/admin/booking-service-status', [
                'is_paused' => true,
                'reason' => 'Buka kembali 16 April pukul 10.30 WIB.',
            ])
            ->assertRedirect('/admin')
            ->assertStatus(303)
            ->assertSessionHas('status', __('admin.booking_service.note_updated'));

        $updated = BookingServiceStatus::current();
        $this->assertTrue($updated?->is_paused);
        $this->assertSame('Buka kembali 16 April pukul 10.30 WIB.', $updated?->reason);
        $this->assertTrue($originalPausedAt->equalTo($updated?->paused_at));

        // Resuming clears reason and paused_at.
        $this->actingAs($owner)
            ->from('/admin')
            ->patch('/admin/booking-service-status', [
                'is_paused' => false,
                'reason' => 'Should be ignored on resume',
            ])
            ->assertRedirect('/admin')
            ->assertStatus(303)
            ->assertSessionHas('status', __('admin.booking_service.resumed'));

        $resumed = BookingServiceStatus::current();
        $this->assertFalse($resumed?->is_paused);
        $this->assertNull($resumed?->reason);
        $this->assertNull($resumed?->paused_at);
    }

    public function test_booking_staff_can_pause_without_note_and_resume(): void
    {
        $staff = User::factory()->bookingStaff()->create(['name' => 'Staf Resepsionis']);

        $this->actingAs($staff)
            ->from('/admin')
            ->patch('/admin/booking-service-status', [
                'is_paused' => true,
                'reason' => '   ',
            ])
            ->assertRedirect('/admin')
            ->assertStatus(303);

        $status = BookingServiceStatus::current();
        $this->assertTrue($status?->is_paused);
        $this->assertNull($status?->reason);
        $this->assertSame($staff->id, $status?->updated_by_user_id);

        $this->actingAs($staff)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('adminBookingService.isPaused', true)
                ->where('adminBookingService.reason', null)
                ->where('adminBookingService.updatedByName', 'Staf Resepsionis')
                ->where('adminBookingService.canToggle', true));

        $this->actingAs($staff)
            ->from('/admin')
            ->patch('/admin/booking-service-status', ['is_paused' => false])
            ->assertRedirect('/admin')
            ->assertStatus(303);

        $this->assertFalse(BookingServiceStatus::isPaused());
    }

    public function test_unauthorized_users_cannot_toggle_online_booking_status(): void
    {
        $readOnlyStaff = User::factory()->admin()->create();
        $customer = User::factory()->create();

        $this->patch('/admin/booking-service-status', ['is_paused' => true])
            ->assertRedirect(route('login', absolute: false));

        $this->actingAs($customer)
            ->patch('/admin/booking-service-status', ['is_paused' => true])
            ->assertForbidden();

        $this->actingAs($readOnlyStaff)
            ->patch('/admin/booking-service-status', ['is_paused' => true])
            ->assertForbidden();

        $this->actingAs($readOnlyStaff)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('adminBookingService.isPaused', false)
                ->where('adminBookingService.canToggle', false));

        $this->assertFalse(BookingServiceStatus::isPaused());
    }

    public function test_toggle_validates_payload(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)
            ->patch('/admin/booking-service-status', [
                'is_paused' => 'not-a-boolean',
                'reason' => str_repeat('a', 501),
            ])
            ->assertSessionHasErrors(['is_paused', 'reason']);
    }

    public function test_paused_service_shows_closed_state_and_blocks_new_customer_submissions(): void
    {
        $owner = User::factory()->owner()->create();
        $customer = User::factory()->create();

        // Create one booking before pause so we verify existing bookings & idempotency still work.
        $existingKey = (string) Str::uuid();
        $existingPayload = $this->validBookingPayload(['submission_key' => $existingKey]);
        $this->actingAs($customer)->post('/bookings', $existingPayload)->assertStatus(303);
        $existingBooking = Booking::query()->firstOrFail();

        // Pause online booking.
        $this->actingAs($owner)
            ->patch('/admin/booking-service-status', [
                'is_paused' => true,
                'reason' => 'Sedang libur operasional hingga 20 September.',
            ])
            ->assertStatus(303);

        // /booking renders closed state with optional note.
        $this->get('/booking')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Booking')
                ->where('bookingService.isPaused', true)
                ->where('bookingService.reason', 'Sedang libur operasional hingga 20 September.'));

        // Guest handoff redirects back to /booking instead of starting registration.
        $this->post('/booking/handoff', [
            'service' => 'nezuko',
            'mode' => 'regular',
            'duration' => '90',
            'intent' => 'register',
        ])->assertRedirect('/booking')->assertStatus(303);

        // New customer submission is rejected server-side.
        $this->actingAs($customer)
            ->from('/booking')
            ->post('/bookings', $this->validBookingPayload())
            ->assertRedirect('/booking')
            ->assertSessionHasErrors('submission_key');

        $this->assertDatabaseCount('bookings', 1);

        // Idempotent retry of the already-saved booking still resolves to that booking.
        $this->actingAs($customer)
            ->post('/bookings', $existingPayload)
            ->assertRedirect('/bookings/'.$existingBooking->reference)
            ->assertStatus(303);

        // Existing customer bookings remain viewable.
        $this->actingAs($customer)
            ->get('/bookings')
            ->assertOk();

        $this->actingAs($customer)
            ->get('/bookings/'.$existingBooking->reference)
            ->assertOk();

        // Public home and services pages stay accessible.
        $this->get('/')->assertOk();
        $this->get('/services')->assertOk();

        // Staff manual booking still works while online customer booking is paused.
        $this->actingAs($owner)
            ->post('/admin/bookings', [
                'source' => 'walk_in',
                'name' => 'Tamu Walk In',
                'phone' => '+6281234567890',
                'service' => 'nezuko',
                'mode' => 'regular',
                'duration' => 90,
                'extension' => null,
                'date' => '2026-09-07',
                'time' => '11:00',
                'guests' => 1,
                'notes' => null,
                'approve' => false,
                'submission_key' => (string) Str::uuid(),
                'expected_total_price_idr' => 265000,
            ])
            ->assertStatus(303);

        $this->assertDatabaseCount('bookings', 2);

        // Reopening allows new online customer submissions again.
        $this->actingAs($owner)
            ->patch('/admin/booking-service-status', ['is_paused' => false])
            ->assertStatus(303);

        $this->actingAs($customer)
            ->post('/bookings', $this->validBookingPayload())
            ->assertStatus(303);

        $this->assertDatabaseCount('bookings', 3);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validBookingPayload(array $overrides = []): array
    {
        return [
            'name' => 'Ayu Lestari',
            'phone' => '+6281234567890',
            'service' => 'nezuko',
            'mode' => 'regular',
            'duration' => 90,
            'extension' => null,
            'date' => '2026-09-07',
            'time' => '13:00',
            'guests' => 1,
            'notes' => null,
            'payment_preference' => 'at_spa',
            'submission_key' => (string) Str::uuid(),
            'expected_total_price_idr' => 265000,
            ...$overrides,
        ];
    }
}
