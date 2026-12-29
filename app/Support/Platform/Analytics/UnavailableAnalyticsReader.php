<?php

namespace App\Support\Platform\Analytics;

use App\Contracts\Analytics\AnalyticsReaderInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;

class UnavailableAnalyticsReader implements AnalyticsReaderInterface
{
    public function campaignPerformance(
        Authenticatable $operator,
        int $organisationId,
        ?int $productId = null,
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $until = null,
    ): array
    {
        throw new LogicException('The configured analytics reader backend is unavailable.');
    }

    public function audienceGrowth(Authenticatable $operator, int $organisationId, ?int $productId = null): array
    {
        throw new LogicException('The configured analytics reader backend is unavailable.');
    }
}
