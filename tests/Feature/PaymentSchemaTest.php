<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_tables_columns_and_booking_index_exist(): void
    {
        foreach (['payments', 'payment_webhook_events', 'payment_refunds'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table [{$table}]");
        }
        $this->assertTrue(Schema::hasColumns('payments', [
            'id', 'booking_id', 'provider', 'provider_order_id', 'provider_transaction_id',
            'amount_idr', 'currency', 'payment_channel', 'state', 'snap_token', 'checkout_url',
            'expires_at', 'paid_at', 'last_error_code', 'last_error_message', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('payment_webhook_events', [
            'id', 'provider', 'deduplication_hash', 'provider_order_id', 'provider_transaction_id',
            'transaction_status', 'fraud_status', 'gross_amount', 'payload', 'processed_at',
            'outcome', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('payment_refunds', [
            'id', 'payment_id', 'booking_id', 'idempotency_key', 'trigger', 'amount_idr',
            'mode', 'state', 'provider_refund_key', 'provider_status_message', 'actor_user_id',
            'staff_note', 'refunded_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasIndex('bookings', 'bookings_user_status_index'));
    }

    public function test_unique_constraints_and_foreign_key_cascades_work_cleanly(): void
    {
        $staff = User::factory()->admin()->create();
        $booking = Booking::factory()->create(['status' => BookingStatus::AwaitingPayment]);

        $payment = (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider' => 'midtrans',
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'currency' => 'IDR',
            'state' => PaymentState::AwaitingCustomer,
        ]);
        $payment->save();

        $refund = (new PaymentRefund)->forceFill([
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
            'idempotency_key' => "refund:{$payment->id}:staff_cancel",
            'trigger' => 'staff_cancel',
            'amount_idr' => 265000,
            'mode' => 'manual_fallback',
            'state' => RefundState::RefundDue,
            'actor_user_id' => $staff->id,
        ]);
        $refund->save();

        $event = (new PaymentWebhookEvent)->forceFill([
            'provider' => 'midtrans',
            'deduplication_hash' => hash('sha256', 'event-1'),
            'provider_order_id' => $payment->provider_order_id,
            'transaction_status' => 'settlement',
            'gross_amount' => '265000.00',
            'payload' => ['order_id' => $payment->provider_order_id],
        ]);
        $event->save();

        foreach ([
            fn () => (new Payment)->forceFill([
                'booking_id' => $booking->id,
                'provider_order_id' => $payment->provider_order_id,
                'amount_idr' => 265000,
                'state' => PaymentState::PendingIntent,
            ])->save(),
            fn () => (new PaymentRefund)->forceFill([
                'payment_id' => $payment->id,
                'booking_id' => $booking->id,
                'idempotency_key' => $refund->idempotency_key,
                'trigger' => 'staff_cancel',
                'amount_idr' => 265000,
                'mode' => 'manual_fallback',
                'state' => RefundState::RefundDue,
            ])->save(),
            fn () => (new PaymentWebhookEvent)->forceFill([
                'deduplication_hash' => $event->deduplication_hash,
                'provider_order_id' => $payment->provider_order_id,
                'transaction_status' => 'settlement',
                'gross_amount' => '265000.00',
                'payload' => [],
            ])->save(),
        ] as $duplicateInsert) {
            try {
                $duplicateInsert();
                $this->fail('Expected unique constraint violation.');
            } catch (QueryException) {
                // Expected
            }
        }

        $staff->delete();
        $this->assertNull($refund->fresh()->actor_user_id);

        $booking->delete();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_models_guard_mass_assignment_coerce_utc_timestamps_and_expose_booking_relations(): void
    {
        foreach ([Payment::class, PaymentWebhookEvent::class, PaymentRefund::class] as $modelClass) {
            try {
                new $modelClass(['id' => 999]);
                $this->fail("Expected MassAssignmentException for {$modelClass}");
            } catch (MassAssignmentException) {
                // Expected
            }
        }

        $this->assertTrue(PaymentState::Paid->isSettled());
        $this->assertTrue(PaymentState::LatePaidRefundNeeded->isSettled());
        $this->assertFalse(PaymentState::AwaitingCustomer->isSettled());
        $this->assertTrue(PaymentState::PendingIntent->canAcquireSnapToken());
        $this->assertTrue(PaymentState::Failed->canAcquireSnapToken());
        $this->assertTrue(PaymentState::Expired->canAcquireSnapToken());
        $this->assertFalse(PaymentState::Paid->canAcquireSnapToken());
        $this->assertTrue(PaymentState::Cancelled->isTerminal());

        $this->assertTrue(RefundState::Requested->isOpen());
        $this->assertTrue(RefundState::RefundDue->isOpen());
        $this->assertTrue(RefundState::RefundDue->requiresManualAction());
        $this->assertTrue(RefundState::Refunded->isTerminal());

        $jakarta = CarbonImmutable::parse('2026-12-01 17:30:00', 'Asia/Jakarta');
        $booking = Booking::factory()->create();

        $payment1 = (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider_order_id' => $booking->reference.'-1',
            'amount_idr' => 265000,
            'state' => PaymentState::Failed,
            'expires_at' => $jakarta,
        ]);
        $payment1->save();

        $payment2 = (new Payment)->forceFill([
            'booking_id' => $booking->id,
            'provider_order_id' => $booking->reference.'-2',
            'amount_idr' => 265000,
            'state' => PaymentState::Paid,
            'expires_at' => $jakarta,
            'paid_at' => $jakarta,
        ]);
        $payment2->save();

        $refund = (new PaymentRefund)->forceFill([
            'payment_id' => $payment2->id,
            'booking_id' => $booking->id,
            'idempotency_key' => "refund:{$payment2->id}:customer_cancel",
            'trigger' => 'customer_cancel',
            'amount_idr' => 265000,
            'mode' => 'midtrans_api',
            'state' => RefundState::Refunded,
            'refunded_at' => $jakarta,
        ]);
        $refund->save();

        $event = (new PaymentWebhookEvent)->forceFill([
            'deduplication_hash' => hash('sha256', 'utc-check'),
            'provider_order_id' => $payment2->provider_order_id,
            'transaction_status' => 'settlement',
            'gross_amount' => '265000.00',
            'payload' => ['status_code' => '200'],
            'processed_at' => $jakarta,
        ]);
        $event->save();

        $this->assertSame('2026-12-01 10:30:00', DB::table('payments')->where('id', $payment2->id)->value('expires_at'));
        $this->assertSame('2026-12-01 10:30:00', DB::table('payments')->where('id', $payment2->id)->value('paid_at'));
        $this->assertSame('2026-12-01 10:30:00', DB::table('payment_refunds')->where('id', $refund->id)->value('refunded_at'));
        $this->assertSame('2026-12-01 10:30:00', DB::table('payment_webhook_events')->where('id', $event->id)->value('processed_at'));

        $this->assertSame('UTC', $payment2->fresh()->paid_at->timezoneName);
        $this->assertCount(2, $booking->payments);
        $this->assertSame($payment2->id, $booking->latestPayment->id);
        $this->assertCount(1, $booking->refunds);
        $this->assertSame($booking->id, $payment2->booking->id);
        $this->assertCount(1, $payment2->refunds);
        $this->assertSame($payment2->id, $refund->payment->id);
    }

    public function test_migration_down_cleanly_drops_payment_tables_and_index(): void
    {
        try {
            Artisan::call('migrate:rollback', ['--force' => true, '--step' => 1]);

            $this->assertFalse(Schema::hasTable('payment_refunds'));
            $this->assertFalse(Schema::hasTable('payment_webhook_events'));
            $this->assertFalse(Schema::hasTable('payments'));
            $this->assertFalse(Schema::hasIndex('bookings', 'bookings_user_status_index'));
        } finally {
            Artisan::call('migrate', ['--force' => true]);
            RefreshDatabaseState::$migrated = false;
        }
    }
}
