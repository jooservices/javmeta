<?php

declare(strict_types=1);

namespace App\Console\Commands\Crawler;

use App\Services\Browser\BrowserHousekeeping;
use Illuminate\Console\Command;

final class BrowserHousekeepingCommand extends Command
{
    protected $signature = 'crawler:browser-housekeeping';

    protected $description = 'Destroy FlareSolverr sessions that stayed open too long, read the Playwright status and write a crawl event when a threshold is crossed.';

    public function handle(BrowserHousekeeping $housekeeping): int
    {
        $snapshot = $housekeeping->run();
        if ($snapshot === null) {
            $this->info('Browser housekeeping is off or no browser service is configured.');

            return self::SUCCESS;
        }

        $this->table(
            ['Sessions open', 'Sessions destroyed', 'Playwright queued', 'Playwright active', 'Playwright RSS (MB)'],
            [[
                $snapshot['sessions_open'] ?? 'unknown',
                $snapshot['sessions_destroyed'],
                $snapshot['playwright_queued'] ?? 'unknown',
                $snapshot['playwright_active'] ?? 'unknown',
                $snapshot['playwright_rss_mb'] ?? 'unknown',
            ]],
        );

        return self::SUCCESS;
    }
}
