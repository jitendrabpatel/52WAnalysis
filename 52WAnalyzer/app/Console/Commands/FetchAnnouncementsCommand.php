<?php

namespace App\Console\Commands;

use App\Services\Insights\AnnouncementFeedImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('insights:fetch-announcements {--force : Fetch even if the feeds were read a few minutes ago}')]
#[Description("Collect NSE and BSE corporate announcements (the exchanges' feeds only hold the current day, so run this often)")]
class FetchAnnouncementsCommand extends Command
{
    public function handle(AnnouncementFeedImporter $announcements): int
    {
        $results = $announcements->import((bool) $this->option('force'));

        foreach (['nse' => 'NSE', 'bse' => 'BSE'] as $key => $label) {
            $result = $results[$key];
            $this->line($result['ok'] ? "{$label}: {$result['items']} new filings stored." : "{$label}: {$result['note']}");
        }

        return collect($results)->every(fn (array $result): bool => $result['ok']) ? self::SUCCESS : self::FAILURE;
    }
}
