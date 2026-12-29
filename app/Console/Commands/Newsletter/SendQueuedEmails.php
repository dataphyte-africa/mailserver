<?php

namespace App\Console\Commands\Newsletter;

use App\Jobs\Newsletter\SendNewsletterEmailJob;
use App\Models\Campaign;
use App\Models\CampaignSend;
use App\Services\Newsletter\CampaignFinalizer;
use App\Services\Newsletter\CampaignSendRetryService;
use App\Services\Newsletter\CampaignSenderAuthorization;
use Illuminate\Console\Command;

/**
 * Processes queued campaign sends directly (bypasses Redis queue).
 * Uses the shared send-rate throttle configured for the normal email queue.
 */
class SendQueuedEmails extends Command
{
    protected $signature   = 'campaigns:send-queued
        {--campaign= : Limit to specific campaign ID}
        {--retry-failed : Requeue retryable failed sends before processing}';
    protected $description = 'Send queued campaign emails directly, with optional retry of transient failures';

    public function handle(CampaignFinalizer $finalizer, CampaignSendRetryService $retryService): void
    {
        $campaignId = $this->option('campaign');

        if ($this->option('retry-failed')) {
            $requeued = 0;
            $candidates = $retryService->retryableFailuresQuery($campaignId)->select('campaign_id');
            Campaign::whereIn('id', $candidates)->eachById(function ($campaign) use ($retryService, &$requeued) {
                if (! app(CampaignSenderAuthorization::class)->allows($campaign)) {
                    $this->warn("Campaign #{$campaign->id}: ".CampaignSenderAuthorization::MESSAGE);
                    return;
                }
                $requeued += $retryService->requeueRetryableFailures($campaign->id);
            });
            $this->info("Re-queued {$requeued} retryable failed sends.");
        }

        $query = CampaignSend::where('status', 'queued');

        if ($campaignId) {
            $query->where('campaign_id', $campaignId);
        }

        $total = $query->count();
        $rate = max(1, (int) config('newsletter.send_rate', 50));
        $this->info("Processing {$total} queued sends at {$rate}/min...");

        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $batchCount = 0;
        $processedCampaignIds = [];

        $query->chunkById(50, function ($sends) use (&$sent, &$failed, &$skipped, &$batchCount, &$processedCampaignIds) {
            foreach ($sends as $send) {
                $processedCampaignIds[$send->campaign_id] = true;
                try {
                    $job = new SendNewsletterEmailJob($send->id);
                    $job->handle();
                    match ($send->fresh()?->status) {
                        'sent', 'delivered', 'opened', 'clicked' => $sent++,
                        'failed' => $failed++,
                        default => $skipped++,
                    };
                } catch (\Throwable $e) {
                    $this->warn("Send #{$send->id} failed: " . $e->getMessage());
                    $failed++;
                }

                $batchCount++;

                if ($batchCount % 100 === 0) {
                    $this->line("Progress: {$batchCount} processed, {$sent} sent, {$failed} failed");
                }
            }
        });

        $this->info("Done. Sent: {$sent} | Failed: {$failed} | Skipped or deferred: {$skipped}");

        // Reconcile any sending campaign that has no queued sends left.
        $this->finalizeCampaigns($finalizer, $campaignId, array_keys($processedCampaignIds));
    }

    private function finalizeCampaigns(CampaignFinalizer $finalizer, ?string $campaignId, array $processedIds): void
    {
        $sending = Campaign::where(fn ($query) => $query->where('status', 'sending')
            ->orWhere(fn ($retry) => $retry->whereKey($processedIds)->whereIn('status', ['partial', 'failed'])))
            ->when($campaignId, fn ($query) => $query->whereKey($campaignId))->get();

        foreach ($sending as $campaign) {
            $status = $finalizer->finalize($campaign);

            if ($status !== null) {
                $this->line("Campaign #{$campaign->id} marked as {$status}.");
            }
        }
    }
}
