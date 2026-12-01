<?php

namespace App\Http\Controllers\Settings;

use App\Enums\BookingStatus;
use App\Exceptions\FinalAdministratorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\Booking;
use App\Models\TelegramEnrollment;
use App\Models\TelegramStaffLink;
use App\Models\User;
use App\Support\Staff\StaffAccessLock;
use App\Support\Staff\StaffAuthority;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Throwable;

class ProfileController extends Controller
{
    public function show(Request $request): Response
    {
        $activeBookingsCount = Booking::query()
            ->where('user_id', $request->user()->getKey())
            ->whereIn('status', [
                BookingStatus::Pending->value,
                BookingStatus::AwaitingPayment->value,
                BookingStatus::Confirmed->value,
            ])
            ->count();

        return inertia('Profile', [
            'activeBookingsCount' => $activeBookingsCount,
        ]);
    }
    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $emailChanged = false;
        (new StaffAccessLock)->run(function () use ($request, &$emailChanged): void {
            $emailChanged = false;
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $attributes = $request->safe()->only(['name', 'email', 'phone']);
            if ($user->email !== $attributes['email']) {
                StaffAuthority::protectEmailChange($user);
                Password::broker()->deleteToken($user);
                $attributes = [...$attributes, 'email_verified_at' => null];
                $emailChanged = true;
            }
            $user->forceFill($attributes)->save();
        });

        if (! $emailChanged) {
            return to_route('profile.edit');
        }

        // The new address gets its own link at once, and the account waits on the
        // verify page, so a mistyped address can be fixed from there too.
        try {
            $request->user()->refresh()->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            report($exception);

            return to_route('verification.notice')->with('status', 'verification-link-failed');
        }

        return to_route('verification.notice')->with('status', 'verification-link-sent');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'string'],
        ]);

        $userId = $request->user()->getKey();

        try {
            (new StaffAccessLock)->run(function () use ($userId, $request): void {
                $user = User::query()
                    ->whereKey($userId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! Hash::check($request->input('password'), $user->password)) {
                    throw ValidationException::withMessages(['password' => __('validation.current_password')]);
                }

                StaffAuthority::protectDeletion($user);

                $this->clearTelegramAccessForDeletedAccount($user);

                Password::broker()->deleteToken($user);

                $user->delete();
            });
        } catch (FinalAdministratorException) {
            throw ValidationException::withMessages([
                'password' => __('auth.final_administrator'),
            ]);
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('status', 'account-deleted');
    }

    private function clearTelegramAccessForDeletedAccount(User $user): void
    {
        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
        if (Schema::hasTable('telegram_enrollments')) {
            TelegramEnrollment::query()
                ->where('user_id', $user->id)
                ->whereNull('activated_at')
                ->whereNull('cancelled_at')
                ->update(['cancelled_at' => $now]);
        }
        if (Schema::hasTable('telegram_staff_links')) {
            $link = TelegramStaffLink::query()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($link !== null) {
                if (Schema::hasTable('telegram_staff_link_changes')) {
                    DB::table('telegram_staff_link_changes')->insert([
                        'target_user_id' => null,
                        'target_name' => $user->name,
                        'telegram_user_id' => $link->telegram_user_id,
                        'action' => 'revoked',
                        'actor_user_id' => null,
                        'actor_name' => $user->name,
                        'created_at' => $now,
                    ]);
                }
                $link->delete();
            }
        }
    }
}
