<?php

declare(strict_types=1);

// Resolved before the global function for every unqualified usleep() call inside this crawlerx namespace, which is
// the date-gap pause of the Maker CMS listing walker (vendor/jooservices/crawlerx, Types/Listing.php). Test-only:
// loaded by Tests\Support\RunsCrawlerxFixtures while crawlerx HTTP is faked.

namespace JOOservices\CrawlerX\Adapters\Shared\MakerCms\Types;

use Tests\Support\RecordedCrawlerxDelays;

function usleep(int $microseconds): void
{
    RecordedCrawlerxDelays::record($microseconds);
}
