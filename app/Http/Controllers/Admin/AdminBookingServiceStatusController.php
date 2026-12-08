<?php

namespace App\Http\Controllers\Admin;

use App\Actions\UpdateBookingServiceStatus;
use App\Http\Controllers\Controller;
use App\Policies\BookingPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AdminBookingServiceStatusController extends Controller
{
    public function update(Request $request, UpdateBookingServiceStatus $updateStatus): RedirectResponse
    {
        abort_unless((new BookingPolicy)->toggleOnlineBooking($request->user()), 403);

        $validated = $request->validate([
            'is_paused' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $isPaused = (bool) $validated['is_paused'];
        $result = $updateStatus(
            $request->user(),
            $isPaused,
            isset($validated['reason']) && is_string($validated['reason']) ? $validated['reason'] : null,
        );

        $message = match (true) {
            $isPaused && $result['wasPaused'] => __('admin.booking_service.note_updated'),
            $isPaused => __('admin.booking_service.paused'),
            default => __('admin.booking_service.resumed'),
        };

        return back(status: 303)->with('status', $message);
    }
}
