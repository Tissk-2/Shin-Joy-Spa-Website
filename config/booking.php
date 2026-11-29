<?php

return [
    // Parsed, so every reader sees a real boolean: true/1/yes/on turn room scheduling on, anything else is off. Left as
    // a string, "1" enforced rooms at approval while the customer form and bookings:readiness said scheduling was off.
    'scheduling_enabled' => filter_var(env('BOOKING_SCHEDULING_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Customer status emails; off until real mail delivery has been checked. true/1/yes/on turn them on, anything
    // else is off: the handler checks for exactly true, so a "1" left as a string would skip every email.
    'customer_notices_enabled' => filter_var(env('BOOKING_CUSTOMER_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Online QRIS payments via Midtrans; off until Sandbox/Production keys and webhook are configured.
    'online_payments_enabled' => filter_var(env('BOOKING_ONLINE_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Canonical integer minutes (no leading zeros); invalid/blank values resolve to null so BookingSettingsInput::provider() fails closed when online payments are on.
    'minimum_provider_checkout_minutes' => ($checkoutMinutes = env('BOOKING_MINIMUM_PROVIDER_CHECKOUT_MINUTES', 15)) === null || $checkoutMinutes === ''
        ? null
        : (is_int($checkoutMinutes)
            ? $checkoutMinutes
            : (is_string($checkoutMinutes) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $checkoutMinutes) === 1 ? (int) $checkoutMinutes : null)),
    'customer_self_cancel_cutoff_hours' => ($cutoffHours = env('BOOKING_CUSTOMER_SELF_CANCEL_CUTOFF_HOURS', 6)) !== null && $cutoffHours !== '' && (is_int($cutoffHours) || (is_string($cutoffHours) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $cutoffHours) === 1))
        ? (int) $cutoffHours
        : 6,
];
