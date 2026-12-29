<?php

namespace App\Jobs\Newsletter;

use App\Models\Campaign;
use App\Services\Newsletter\AudienceResolver;
use App\Services\Newsletter\CampaignSendRetryService;
use App\Services\Newsletter\CampaignSenderAuthorization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ResumeFailedCampaignSendsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(public readonly int $campaignId) {}

    public function handle(CampaignSendRetryService $retryService): void
    {
        $campaign = Campaign::find($this->campaignId);

        if (! $campaign) {
            Log::warning("ResumeFailedCampaignSendsJob: campaign {$this->campaignId} not found");
            return;
        }

        if (! app(CampaignSenderAuthorization::class)->allows($campaign)) {
            Log::warning(CampaignSenderAuthorization::MESSAGE, ['campaign_id' => $campaign->id]);
            return;
        }

        $retryService->retryableFailuresQuery($campaign->id)->chunkById(500, function ($candidates) use ($campaign, $retryService) {
            DB::transaction(function () use ($campaign, $candidates, $retryService) {
                $sends = $retryService->retryableFailuresQuery($campaign->id)->whereKey($candidates->modelKeys())
                    ->with('subscriber')->lockForUpdate()->get();
                $campaign->load('audiences.targetable');
                $resolver = app(AudienceResolver::class);
                [$eligible, $skipped] = $sends->partition(fn ($send) => $send->subscriber
                    && $resolver->includesSubscriber($campaign, $send->subscriber));
                if ($skipped->isNotEmpty()) {
                    $campaign->sends()->whereKey($skipped->modelKeys())->update([
                        'status' => 'skipped', 'bounce_reason' => 'No longer eligible for this audience',
                    ]);
                }
                $ids = $eligible->modelKeys();
                if ($ids === []) {
                    return;
                }

                $retryService->requeueRetryableFailures($campaign->id, $ids);
                $campaign->update(['status' => 'sending']);
                foreach ($ids as $id) {
                    SendNewsletterEmailJob::dispatch($id)->onQueue('emails')->afterCommit();
                }
            });
        });
    }
}
