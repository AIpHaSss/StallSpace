<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AdminLoginAttemptLimiter
{
    private const LIMITER_NAME = 'admin-login';

    public static function key(Request $request): string
    {
        return Str::lower(trim((string) $request->input('username', '')))
            .'|'.$request->ip();
    }

    public static function clear(Request $request): void
    {
        RateLimiter::clear(md5(self::LIMITER_NAME.self::key($request)));
    }
}
