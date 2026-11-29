<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('provider', 32)->default('midtrans');
            $table->string('provider_order_id', 64)->unique('payments_provider_order_id_unique');
            $table->string('provider_transaction_id', 100)->nullable()->index('payments_provider_transaction_id_index');
            $table->unsignedBigInteger('amount_idr');
            $table->string('currency', 3)->default('IDR');
            $table->string('payment_channel', 32)->nullable();
            $table->string('state', 32)->index('payments_state_index');
            $table->string('snap_token', 255)->nullable();
            $table->string('checkout_url', 512)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error_message', 255)->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'state'], 'payments_booking_state_index');
        });

        Schema::create('payment_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32)->default('midtrans');
            $table->char('deduplication_hash', 64)->unique('payment_webhook_events_dedup_hash_unique');
            $table->string('provider_order_id', 64)->index('payment_webhook_events_order_id_index');
            $table->string('provider_transaction_id', 100)->nullable();
            $table->string('transaction_status', 32);
            $table->string('fraud_status', 32)->nullable();
            $table->string('gross_amount', 32);
            $table->json('payload');
            $table->dateTime('processed_at')->nullable();
            $table->string('outcome', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('idempotency_key', 80)->unique('payment_refunds_idempotency_key_unique');
            $table->string('trigger', 32);
            $table->unsignedBigInteger('amount_idr');
            $table->string('mode', 24);
            $table->string('state', 32)->index('payment_refunds_state_index');
            $table->string('provider_refund_key', 100)->nullable();
            $table->string('provider_status_message', 255)->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('staff_note', 500)->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'state'], 'payment_refunds_booking_state_index');
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->index(['user_id', 'status'], 'bookings_user_status_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('bookings', 'bookings_user_status_index')) {
            Schema::table('bookings', function (Blueprint $table): void {
                $table->dropIndex('bookings_user_status_index');
            });
        }

        Schema::dropIfExists('payment_refunds');
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payments');
    }
};
