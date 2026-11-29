<?php

namespace Tests\Feature;

use Tests\TestCase;

class BookingConfigurationTest extends TestCase
{
    public function test_the_scheduling_switch_reads_the_usual_true_and_false_spellings(): void
    {
        try {
            // Approval tests the switch as truthy, the customer form and bookings:readiness test === true: "1" must be
            // true and "off" false for every one of them, never a string that some count as on and others as off.
            foreach (['true' => true, '1' => true, 'yes' => true, 'on' => true, 'false' => false, '0' => false, 'no' => false, 'off' => false, '' => false] as $value => $expected) {
                $this->setEnv('BOOKING_SCHEDULING_ENABLED', (string) $value);
                $this->assertSame($expected, (require config_path('booking.php'))['scheduling_enabled'], "value '{$value}'");
            }

            $this->setEnv('BOOKING_SCHEDULING_ENABLED', null);
            $this->assertFalse((require config_path('booking.php'))['scheduling_enabled']);
        } finally {
            $this->setEnv('BOOKING_SCHEDULING_ENABLED', 'false');   // TestCase's forced value
        }
    }

    public function test_the_online_payments_switch_reads_the_usual_true_and_false_spellings(): void
    {
        try {
            foreach (['true' => true, '1' => true, 'yes' => true, 'on' => true, 'false' => false, '0' => false, 'no' => false, 'off' => false, '' => false] as $value => $expected) {
                $this->setEnv('BOOKING_ONLINE_PAYMENTS_ENABLED', (string) $value);
                $this->assertSame($expected, (require config_path('booking.php'))['online_payments_enabled'], "value '{$value}'");
            }

            $this->setEnv('BOOKING_ONLINE_PAYMENTS_ENABLED', null);
            $this->assertFalse((require config_path('booking.php'))['online_payments_enabled']);
        } finally {
            $this->setEnv('BOOKING_ONLINE_PAYMENTS_ENABLED', 'false');
        }
    }

    public function test_minimum_provider_checkout_minutes_validates_canonical_integers_and_defaults_to_15(): void
    {
        try {
            $this->setEnv('BOOKING_MINIMUM_PROVIDER_CHECKOUT_MINUTES', null);
            $this->assertSame(15, (require config_path('booking.php'))['minimum_provider_checkout_minutes']);

            $this->setEnv('BOOKING_MINIMUM_PROVIDER_CHECKOUT_MINUTES', '20');
            $this->assertSame(20, (require config_path('booking.php'))['minimum_provider_checkout_minutes']);

            foreach (['', '01', '1.5', '-5', 'abc', '15 '] as $invalid) {
                $this->setEnv('BOOKING_MINIMUM_PROVIDER_CHECKOUT_MINUTES', $invalid);
                $this->assertNull((require config_path('booking.php'))['minimum_provider_checkout_minutes'], "invalid '{$invalid}'");
            }
        } finally {
            $this->setEnv('BOOKING_MINIMUM_PROVIDER_CHECKOUT_MINUTES', '15');
        }
    }

    public function test_customer_self_cancel_cutoff_hours_validates_canonical_integers_and_defaults_to_6(): void
    {
        try {
            $this->setEnv('BOOKING_CUSTOMER_SELF_CANCEL_CUTOFF_HOURS', null);
            $this->assertSame(6, (require config_path('booking.php'))['customer_self_cancel_cutoff_hours']);

            $this->setEnv('BOOKING_CUSTOMER_SELF_CANCEL_CUTOFF_HOURS', '12');
            $this->assertSame(12, (require config_path('booking.php'))['customer_self_cancel_cutoff_hours']);

            $this->setEnv('BOOKING_CUSTOMER_SELF_CANCEL_CUTOFF_HOURS', '0');
            $this->assertSame(0, (require config_path('booking.php'))['customer_self_cancel_cutoff_hours']);

            foreach (['', '06', '-1', 'abc'] as $invalid) {
                $this->setEnv('BOOKING_CUSTOMER_SELF_CANCEL_CUTOFF_HOURS', $invalid);
                $this->assertSame(6, (require config_path('booking.php'))['customer_self_cancel_cutoff_hours'], "invalid '{$invalid}'");
            }
        } finally {
            $this->setEnv('BOOKING_CUSTOMER_SELF_CANCEL_CUTOFF_HOURS', '6');
        }
    }

    /** TestCase forces its environment into putenv, $_ENV and $_SERVER, which Env's immutable repository won't change. */
    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
