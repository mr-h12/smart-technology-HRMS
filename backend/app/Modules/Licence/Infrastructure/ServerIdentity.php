<?php

declare(strict_types=1);

namespace App\Modules\Licence\Infrastructure;

use Illuminate\Support\Facades\DB;

/**
 * The code that names this server in its licence. It stays the same over restarts, updates and restores on the same server, and changes when
 * the system is set up on another machine or its data moves to another PostgreSQL.
 */
final class ServerIdentity
{
    public function code(): string
    {
        $file = config()->string('licence.machine_id_file');
        $machine = is_readable($file) ? trim((string) file_get_contents($file)) : '';
        $database = DB::scalar('select system_identifier::text from pg_control_system()');

        // machine-id(5): never show the id itself, only a hash made with the application's own key.
        $hash = hash_hmac('sha256', "{$machine}|{$database}", 'smart-tech-hrms.licence');

        return implode('-', str_split(strtoupper(substr($hash, 0, 16)), 4));
    }
}
