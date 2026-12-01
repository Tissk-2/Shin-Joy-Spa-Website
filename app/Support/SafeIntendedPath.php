<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Throwable;

class SafeIntendedPath
{
    public static function peek(Request $request): ?string
    {
        return self::validate($request->session()->get('url.intended'));
    }

    public static function pull(Request $request): ?string
    {
        return self::validate($request->session()->pull('url.intended'));
    }

    public static function pullForUser(Request $request, ?Authenticatable $user): ?string
    {
        return self::forUser(self::pull($request), $user);
    }

    public static function retain(Request $request): void
    {
        if ($request->session()->has('url.intended') && self::peek($request) === null) {
            $request->session()->forget('url.intended');
        }
    }

    public static function retainForUser(Request $request, ?Authenticatable $user): void
    {
        if (! $request->session()->has('url.intended')) {
            return;
        }

        if (self::forUser(self::peek($request), $user) === null) {
            $request->session()->forget('url.intended');
        }
    }

    private static function forUser(?string $target, ?Authenticatable $user): ?string
    {
        if ($target === null || $user === null) {
            return $target;
        }

        $path = parse_url($target, PHP_URL_PATH) ?: '/';
        if (($path === '/admin' || str_starts_with($path, '/admin/'))
            && (! $user instanceof User || ! $user->isAdmin())) {
            return null;
        }

        try {
            $route = app('router')->getRoutes()->match(Request::create($target));
            if ($route->getName() === 'verification.verify'
                && (string) $route->parameter('id') !== (string) $user->getAuthIdentifier()) {
                return null;
            }
        } catch (Throwable) {
            // Unmatched path falls through to normal redirect handling.
        }

        return $target;
    }

    private static function validate(mixed $intended): ?string
    {
        if (! is_string($intended) || $intended === '' || self::containsUnsafeCharacters($intended)) {
            return null;
        }

        if (str_starts_with($intended, '/')) {
            return self::localPath($intended);
        }

        $parts = parse_url($intended);

        if ($parts === false || isset($parts['user'], $parts['pass']) || self::origin($intended) !== self::origin((string) config('app.url'))) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return self::localPath($path.$query.$fragment);
    }

    private static function localPath(string $target): ?string
    {
        if (self::containsUnsafeCharacters($target)) {
            return null;
        }

        $parts = parse_url($target);

        if ($parts === false || str_starts_with($target, '//') || isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $normalizedPath = rawurldecode($path);

        if (! str_starts_with($path, '/') || str_starts_with($path, '//')
            || ! str_starts_with($normalizedPath, '/') || str_starts_with($normalizedPath, '//')
            || self::containsUnsafeCharacters($normalizedPath)) {
            return null;
        }

        return $target;
    }

    private static function containsUnsafeCharacters(string $value): bool
    {
        $decoded = rawurldecode($value);

        return str_contains($value, '\\') || str_contains($decoded, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1;
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$host.$port;
    }
}
