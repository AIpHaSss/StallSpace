<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class SuperAdminLoginAttemptLimiter
{
    private const LIMITER_NAME = 'super-admin-login';

    public static function key(Request $request): string
    {
        return Str::upper(trim((string) $request->input('login_id', '')))
            .'|'.$request->ip();
    }

    public static function ipKey(Request $request): string
    {
        return $request->ip() ?? 'unknown';
    }

    public static function clear(Request $request): void
    {
        RateLimiter::clear(md5(self::LIMITER_NAME.self::key($request)));
        RateLimiter::clear(md5(self::LIMITER_NAME.self::ipKey($request)));
    }
}
