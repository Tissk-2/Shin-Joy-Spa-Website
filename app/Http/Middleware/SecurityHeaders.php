<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $onlinePaymentsEnabled = config('booking.online_payments_enabled') === true;
        $cspNonce = null;

        if ($onlinePaymentsEnabled && $request->isMethod('GET') && preg_match('#\Abookings/[^/]+\z#', $request->path()) === 1) {
            $cspNonce = Vite::useCspNonce();
        }

        $response = $next($request);

        $basePolicy = "frame-ancestors 'none'; base-uri 'self'; object-src 'none'";
        $policy = $basePolicy;

        if ($onlinePaymentsEnabled && $request->routeIs('bookings.show')) {
            $isProduction = config('services.midtrans.is_production') === true;
            $snapOrigin = $isProduction ? 'https://app.midtrans.com' : 'https://app.sandbox.midtrans.com';
            $apiOrigin = $isProduction ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
            $nonceSource = is_string($cspNonce) && $cspNonce !== '' ? " 'nonce-{$cspNonce}'" : '';
            $scriptOrigins = "'self'{$nonceSource} {$snapOrigin}";
            $connectOrigins = "'self' {$snapOrigin} {$apiOrigin}";

            if (Vite::isRunningHot()) {
                $hotUrl = trim((string) @file_get_contents(Vite::hotFile()));
                $parts = parse_url($hotUrl);
                if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                    $port = isset($parts['port']) ? ':'.$parts['port'] : '';
                    $wsScheme = $parts['scheme'] === 'https' ? 'wss' : 'ws';
                    $hotOrigin = "{$parts['scheme']}://{$parts['host']}{$port}";
                    $scriptOrigins .= " {$hotOrigin}";
                    $connectOrigins .= " {$hotOrigin} {$wsScheme}://{$parts['host']}{$port}";
                }
            }

            $policy = "{$basePolicy}; script-src {$scriptOrigins}; frame-src 'self' {$snapOrigin} https://www.google.com; connect-src {$connectOrigins}";
        }

        $response->headers->set('Content-Security-Policy', $policy);
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
