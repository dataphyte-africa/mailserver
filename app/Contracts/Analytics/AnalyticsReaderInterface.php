<?php

namespace App\Contracts\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;

interface AnalyticsReaderInterface
{
    /** Campaign send-time window [from, until). Counts are recipient rows across qualifying campaigns. */
    public function campaignPerformance(
        Authenticatable $operator,
        int $organisationId,
        ?int $productId = null,
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $until = null,
    ): array;

    /** Unique joined and currently eligible subscribers, plus the last twelve calendar months of joins. */
    public function audienceGrowth(Authenticatable $operator, int $organisationId, ?int $productId = null): array;
}
