<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Authentication;

use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Identity\Domain\Authentication\AuthenticationRefused;
use App\Modules\Identity\Domain\Authentication\IdentityAuditEvents;
use App\Modules\Identity\Domain\Authentication\RefusalReason;
use App\Modules\Identity\Domain\Authentication\SessionToken;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Identity\Infrastructure\LoginWait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/** Login: the wait first, then the password, then is_active (so a stranger cannot probe who was deactivated). */
final class AuthenticateUser
{
    /**
     * @return array{token: string, user_id: string}
     *
     * @throws AuthenticationRefused
     */
    public function handle(string $email, #[SensitiveParameter] string $password, ?string $ip, ?string $userAgent): array
    {
        $email = mb_strtolower(trim($email));

        // The closure returns the refusal: throwing inside would roll back the failure count.
        $outcome = DB::transaction(function () use ($email, $password, $ip, $userAgent): array|RefusalReason {
            $user = User::where('email', $email)->lockForUpdate()->first();
            // Read under the row lock, so tries sent together wait too; an unknown address waits alike, so the answer names no account.
            if (LoginWait::active($ip, $email)) {
                AuditLog::record(IdentityAuditEvents::LOGIN_BLOCKED, 'users', $user?->id, null, ['reason' => RefusalReason::RateLimited->value, ...($user === null ? ['email' => $email] : [])]);

                return RefusalReason::RateLimited;
            }

            if ($user === null || ! Hash::check($password, $user->password)) {
                LoginWait::failed($ip, $email);
                AuditLog::record(IdentityAuditEvents::LOGIN_FAILED, 'users', $user?->id, null, $user === null ? ['email' => $email] : null);

                return RefusalReason::InvalidCredentials;
            }

            if (! $user->is_active) {
                AuditLog::record(IdentityAuditEvents::LOGIN_BLOCKED, 'users', $user->id, null, ['reason' => RefusalReason::AccountSuspended->value]);

                return RefusalReason::AccountSuspended;
            }

            LoginWait::clear($ip, $email);
            $token = SessionToken::issue();
            $session = $user->sessions()->create([
                'session_id' => $token->fingerprint(),
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'last_activity_at' => now(),
            ]);
            AuditLog::record(IdentityAuditEvents::LOGIN_SUCCEEDED, 'users', $user->id, null, ['session_id' => $session->id], $user->id);

            return ['token' => $token->value, 'user_id' => (string) $user->id];
        });

        if ($outcome instanceof RefusalReason) {
            throw AuthenticationRefused::because($outcome);
        }

        return $outcome;
    }
}
