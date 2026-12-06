<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\BookingAuthContextResolver;
use App\Support\SafeIntendedPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmailVerificationPromptController extends Controller
{
    /**
     * Show the email verification prompt page.
     */
    public function __invoke(Request $request, BookingAuthContextResolver $context): RedirectResponse|Response
    {
        if ($request->user()->hasVerifiedEmail()) {
            $intended = SafeIntendedPath::pullForUser($request, $request->user());

            return redirect($intended ?? route('profile', absolute: false));
        }

        return Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
            'bookingContext' => $context->resolve($request),
            'openEmailChange' => $request->query('change') === '1',
        ]);
    }
}
