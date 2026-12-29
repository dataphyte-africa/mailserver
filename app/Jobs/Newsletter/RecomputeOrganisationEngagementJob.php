<?php

namespace App\Jobs\Newsletter;

use App\Services\Newsletter\GroupEngagementService;
use App\Services\Newsletter\OrganisationEngagementRecalculation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RecomputeOrganisationEngagementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 15;
    public int $timeout = 60;

    // Old queued payloads only contain organisationId.
    public ?string $pageToken = null;

    public function __construct(public readonly int $organisationId, ?string $pageToken = null)
    {
        $this->pageToken = $pageToken;
    }

    public function handle(OrganisationEngagementRecalculation $runs, GroupEngagementService $engagement): void
    {
        if ($this->pageToken === null) {
            $runs->request($this->organisationId, legacyJob: true);

            return;
        }

        $runs->advance($this->organisationId, $this->pageToken, $engagement);
    }

    public function failed(Throwable $exception): void
    {
        if ($this->pageToken !== null) {
            app(OrganisationEngagementRecalculation::class)->fail($this->organisationId, $this->pageToken, $exception);
        }
    }
}
