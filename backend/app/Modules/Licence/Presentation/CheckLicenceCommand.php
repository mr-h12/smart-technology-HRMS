<?php

declare(strict_types=1);

namespace App\Modules\Licence\Presentation;

use App\Modules\Licence\Application\ServerLicence;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Behind `deploy/hrms.sh licence`: this server's code and licence, or whether a text the vendor sent is this server's licence. */
final class CheckLicenceCommand extends Command
{
    protected $signature = 'licence:check {text? : A licence to try before it is installed}';

    protected $description = "Show this server's licence, or try a new one";

    public function handle(ServerLicence $licence): int
    {
        $text = $this->argument('text');
        if (is_string($text)) {
            $refusal = $licence->refusal($text);
            $refusal === null ? $this->line('This licence is for this server.') : $this->error("Refused: {$refusal}.");

            return $refusal === null ? self::SUCCESS : self::FAILURE;
        }
        $status = $licence->status();
        if ($status['state'] === 'not_required') {
            $this->line('Licence: this copy asks for none.');

            return self::SUCCESS;
        }
        $locksAt = Carbon::parse($status['locks_at'])->timezone('Africa/Cairo')->format('Y-m-d H:i');
        $this->line("Server code: {$status['server_code']}");
        $this->line(match ($status['state']) {
            'valid' => "Licence: valid, for {$status['client']}",
            'grace' => "Licence: NONE for this server. Everyone is locked out on {$locksAt} (Cairo).",
            'locked' => "Licence: NONE for this server. Everyone is locked out since {$locksAt} (Cairo). The data is untouched.",
        });

        return self::SUCCESS;
    }
}
