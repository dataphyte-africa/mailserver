<?php

namespace App\Console\Commands\Newsletter;

use App\Services\Newsletter\CampaignSenderAuthorization;
use App\Jobs\Newsletter\DispatchCampaignJob;
use App\Models\Campaign;
use Illuminate\Console\Command;

class DispatchScheduledCampaigns extends Command
{
    protected $signature   = 'campaigns:dispatch-scheduled';
    protected $description = 'Find all scheduled campaigns that are due and dispatch them';

    public function handle(): void
    {
        $due = Campaign::due()->get();

        if ($due->isEmpty()) {
            $this->line('No campaigns due.');
            return;
        }

        $dispatched = 0;
        $senders = app(CampaignSenderAuthorization::class);
        foreach ($due as $campaign) {
            if (! $senders->allows($campaign)) {
                $senders->failPendingDispatch($campaign);
                $this->warn("Campaign #{$campaign->id}: ".CampaignSenderAuthorization::MESSAGE);
                continue;
            }
            $dispatched++;
            DispatchCampaignJob::dispatch($campaign->id)
                ->onQueue('campaigns');

            if ($campaign->team_delivery !== null) {
                // The worker atomically claims editor-authorized campaigns.
                continue;
            }
            Campaign::whereKey($campaign->id)->where('status', 'scheduled')->update([
                'status'  => 'sending',
                'sent_at' => now(),
            ]);

            $this->info("Dispatched campaign #{$campaign->id}: {$campaign->name}");
        }

        $this->info("Total dispatched: {$dispatched}");
    }
}
