<?php

namespace App\Support\Platform\Analytics;

use App\Contracts\Analytics\AnalyticsReaderInterface;
use App\Models\Campaign;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\SubscriberGroup;
use App\Services\Newsletter\AudienceGrowthService;
use App\Services\Platform\CpOperatorScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

class DatabaseAnalyticsReader implements AnalyticsReaderInterface
{
    public function __construct(
        private readonly CpOperatorScope $scope,
        private readonly AudienceGrowthService $growth,
    ) {}

    public function campaignPerformance(
        Authenticatable $operator,
        int $organisationId,
        ?int $productId = null,
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $until = null,
    ): array {
        $products = $this->visibleProducts($operator, $organisationId, $productId);
        if ($from && $until && $until->lessThanOrEqualTo($from)) {
            throw new InvalidArgumentException('The end of the campaign window must follow its start.');
        }

        $timezone = config('app.timezone');
        $row = Campaign::query()->ownedByOrganisation($organisationId)
            ->whereIn('campaigns.product_id', $products->select('id'))
            ->whereHas('product', fn ($p) => $p->whereColumn('products.primary_collection_handle', 'campaigns.collection'))
            ->whereIn('campaigns.status', ['sent', 'sending', 'partial'])
            ->whereNotNull('campaigns.sent_at')
            ->when($from, fn ($q) => $q->where('campaigns.sent_at', '>=', $from->setTimezone($timezone)->format('Y-m-d H:i:s.u')))
            ->when($until, fn ($q) => $q->where('campaigns.sent_at', '<', $until->setTimezone($timezone)->format('Y-m-d H:i:s.u')))
            ->leftJoin('campaign_sends as s', 's.campaign_id', '=', 'campaigns.id')
            ->selectRaw("COUNT(DISTINCT campaigns.id) AS campaigns, COUNT(s.id) AS recipient_rows,
                COUNT(CASE WHEN s.status = 'queued' THEN 1 END) AS queued,
                COUNT(CASE WHEN s.status = 'skipped' THEN 1 END) AS skipped,
                COUNT(CASE WHEN s.status = 'sent' THEN 1 END) AS sent_status,
                COUNT(CASE WHEN s.status IN ('delivered','opened','clicked') THEN 1 END) AS delivered,
                COUNT(s.opened_at) AS opened, COUNT(s.clicked_at) AS clicked,
                COUNT(CASE WHEN s.status = 'bounced' THEN 1 END) AS bounced,
                COUNT(CASE WHEN s.status = 'failed' THEN 1 END) AS failed,
                COUNT(CASE WHEN s.status = 'complained' THEN 1 END) AS complained")
            ->toBase()->first();

        $counts = array_map('intval', (array) $row);
        return $counts + [
            'delivery_rate' => $this->percentage($counts['delivered'], $counts['recipient_rows']),
            'open_rate' => $this->percentage($counts['opened'], $counts['delivered']),
            'click_to_open_rate' => $this->percentage($counts['clicked'], $counts['opened']),
        ];
    }

    public function audienceGrowth(Authenticatable $operator, int $organisationId, ?int $productId = null): array
    {
        $products = $this->visibleProducts($operator, $organisationId, $productId);
        $groups = SubscriberGroup::query()->ownedByOrganisation($organisationId)
            ->where(function ($groups) use ($products, $productId) {
                $groups->where(fn ($public) => $public->where('audience_scope', 'product_public')
                    ->whereIn('product_id', $products->select('id'))
                    ->whereHas('product', fn ($p) => $p->whereColumn('products.primary_collection_handle', 'subscriber_groups.collection_handle')));
                if ($productId === null) {
                    $groups->orWhere(fn ($private) => $private->where('audience_scope', 'organisation_private')->whereNull('product_id'));
                }
            });

        return $this->growth->forGroups($groups);
    }

    private function visibleProducts(Authenticatable $operator, int $organisationId, ?int $productId): Builder
    {
        $allowed = $this->scope->isSuper($operator)
            ? Organisation::whereKey($organisationId)->where('status', 'active')->exists()
            : $this->scope->activeOrganisationId($operator) === $organisationId;
        if (! $allowed) {
            throw new AuthorizationException();
        }

        $products = Product::query()->where('organisation_id', $organisationId)
            ->where('status', 'active')->whereKey($this->scope->productIds($operator));
        if ($productId !== null) {
            $products->whereKey($productId);
            if (! $products->exists()) {
                throw new AuthorizationException();
            }
        }

        return $products;
    }

    private function percentage(int $numerator, int $denominator): float
    {
        return $denominator ? round(100 * $numerator / $denominator, 1) : 0.0;
    }
}
