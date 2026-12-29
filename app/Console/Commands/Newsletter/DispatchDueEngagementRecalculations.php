<?php

namespace App\Console\Commands\Newsletter;

use App\Models\Organisation;
use App\Services\Newsletter\OrganisationEngagementRecalculation;
use Illuminate\Console\Command;

class DispatchDueEngagementRecalculations extends Command
{
    protected $signature = 'newsletter:dispatch-engagement-recalculations';

    protected $description = 'Queue organisation engagement refreshes that have reached their interval.';

    public function handle(OrganisationEngagementRecalculation $runs): int
    {
        Organisation::query()->where('status', 'active')->chunkById(100, function ($organisations) use ($runs) {
            foreach ($organisations as $organisation) {
                $runs->request((int) $organisation->getKey(), onlyIfDue: true);
            }
        });

        return self::SUCCESS;
    }
}
