<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Authentication;

/** Audit event names Identity writes explicitly (User, Role and UserSession are not Audited models). */
final class IdentityAuditEvents
{
    public const LOGIN_SUCCEEDED = 'LOGIN_SUCCEEDED';

    public const LOGIN_FAILED = 'LOGIN_FAILED';

    /** No longer written (owner, 2026-12-24); older rows carry it. */
    public const ACCOUNT_LOCKED = 'ACCOUNT_LOCKED';

    public const LOGIN_BLOCKED = 'LOGIN_BLOCKED';

    public const LOGOUT = 'LOGOUT';

    public const USER_CREATED = 'USER_CREATED';

    public const USER_UPDATED = 'USER_UPDATED';

    public const USER_ACTIVATED = 'USER_ACTIVATED';

    public const USER_DEACTIVATED = 'USER_DEACTIVATED';

    public const USER_DELETED = 'USER_DELETED';

    public const PASSWORD_SET = 'PASSWORD_SET';

    public const ADMIN_SESSION_TERMINATED = 'ADMIN_SESSION_TERMINATED';

    public const ROLE_CREATED = 'ROLE_CREATED';

    public const ROLE_UPDATED = 'ROLE_UPDATED';

    public const ROLE_PERMISSIONS_UPDATED = 'ROLE_PERMISSIONS_UPDATED';

    public const SITE_MANAGERS_UPDATED = 'SITE_MANAGERS_UPDATED';

    public const VIEW_AS_STARTED = 'VIEW_AS_STARTED';

    public const VIEW_AS_ENDED = 'VIEW_AS_ENDED';

    /** Who came in and went out, or tried to: the audit log's «الدخول والخروج» filter. */
    public const SIGN_INS = [
        self::LOGIN_SUCCEEDED, self::LOGIN_FAILED, self::LOGIN_BLOCKED, self::ACCOUNT_LOCKED, self::LOGOUT,
        self::ADMIN_SESSION_TERMINATED, self::VIEW_AS_STARTED, self::VIEW_AS_ENDED,
    ];
}
