<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use Illuminate\Support\Facades\RateLimiter;

/**
 * No password guess locks an account (owner, 2026-12-24): after 5 wrong passwords in a row, the address that typed them waits a minute
 * before each further try at that account. Other addresses and the account's open sessions are not touched.
 */
final class LoginWait
{
    public const FREE_FAILURES = 5;

    public const WAIT_SECONDS = 60;

    /** Failures are "in a row" until a sign-in succeeds or a day passes since the first. */
    private const MEMORY_SECONDS = 86400;

    public static function active(?string $ip, string $email): bool
    {
        return RateLimiter::tooManyAttempts(self::key('wait', $ip, $email), 1);
    }

    public static function failed(?string $ip, string $email): void
    {
        if (RateLimiter::hit(self::key('failures', $ip, $email), self::MEMORY_SECONDS) >= self::FREE_FAILURES) {
            RateLimiter::hit(self::key('wait', $ip, $email), self::WAIT_SECONDS);
        }
    }

    public static function clear(?string $ip, string $email): void
    {
        RateLimiter::clear(self::key('failures', $ip, $email));
        RateLimiter::clear(self::key('wait', $ip, $email));
    }

    private static function key(string $what, ?string $ip, string $email): string
    {
        return "login-{$what}:".hash('sha256', $ip.'|'.$email);
    }
}
