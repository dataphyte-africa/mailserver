<?php

namespace App\Services\Newsletter;

use App\Contracts\Domain\DomainResolverInterface;
use App\Contracts\Domain\ProductUrlGeneratorInterface;
use App\Models\Campaign;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use App\Models\SubscriberSubGroup;
use Illuminate\Support\Facades\URL;

class NewsletterPublicUrlService
{
    public function __construct(
        private readonly ProductUrlGeneratorInterface $productUrls,
        private readonly DomainResolverInterface $domains,
    ) {}

    public function preferencesUrl(Subscriber $subscriber, ?string $collectionHandle = null, Campaign|Organisation|string|int|null $productContext = null): string
    {
        return $this->signedProductUrl('newsletter.preferences.show', $subscriber, $collectionHandle, $productContext);
    }

    public function preferencesUpdateUrl(Subscriber $subscriber, ?string $collectionHandle = null, Campaign|Organisation|string|int|null $productContext = null): string
    {
        return $this->signedProductUrl('newsletter.preferences.update', $subscriber, $collectionHandle, $productContext);
    }

    public function unsubscribeUrl(Subscriber $subscriber, ?string $collectionHandle = null, Campaign|Organisation|string|int|null $productContext = null): string
    {
        return $this->signedProductUrl('newsletter.unsubscribe.show', $subscriber, $collectionHandle, $productContext);
    }

    public function unsubscribeProcessUrl(Subscriber $subscriber, ?string $collectionHandle = null, Campaign|Organisation|string|int|null $productContext = null, ?int $privateGroupId = null): string
    {
        return $this->signedProductUrl('newsletter.unsubscribe.process', $subscriber, $collectionHandle, $productContext, $privateGroupId);
    }

    public function hasValidSignature($request): bool
    {
        return $request->hasValidSignature() || $request->hasValidSignature(false);
    }

    public function browserViewUrl(Campaign $campaign): string
    {
        return $this->campaignUrl($campaign, route('newsletter.archive.show', $campaign, false));
    }

    public function archiveUrl(Campaign $campaign): string
    {
        $customUrl = trim((string) $campaign->product?->past_newsletters_url);
        if ($customUrl !== '' && filter_var($customUrl, FILTER_VALIDATE_URL)
            && parse_url($customUrl, PHP_URL_SCHEME) === 'https') {
            return $customUrl;
        }

        $path = route('newsletter.archive.index', [
            'organisation' => $campaign->organisation_id,
            'collection' => $campaign->collection,
            'product' => $campaign->product_id,
        ], false);

        return $this->campaignUrl($campaign, $path);
    }

    private function campaignUrl(Campaign $campaign, string $path): string
    {
        if ($campaign->product_id) {
            return $this->productUrls->campaignLink((string) $campaign->product_id, $path);
        }

        if ($campaign->organisation_id) {
            $domain = $this->domains->resolveOrganisationDomain((string) $campaign->organisation_id, 'campaign_link');
            if ($domain) {
                return config('platform.domain.platform_scheme', 'https').'://'.$domain.$path;
            }
        }

        return url($path);
    }

    private function signedProductUrl(string $routeName, Subscriber $subscriber, ?string $collectionHandle, Campaign|Organisation|string|int|null $productContext, ?int $privateGroupId = null): string
    {
        if ($productContext instanceof Campaign && $productContext->audience_scope === 'organisation_private') {
            if ($routeName === 'newsletter.unsubscribe.show' || $routeName === 'newsletter.unsubscribe.process') {
                $privateGroupId = $this->privateGroupId($productContext);
            }
            $productContext = $productContext->organisation;
        }
        $productId = $this->productId($productContext, $collectionHandle);
        $organisationId = $this->organisationId($productContext, $collectionHandle, $productId);
        $parameters = array_filter([
            'token' => $subscriber->ensureConfirmationToken(),
            'collection' => $collectionHandle,
            'organisation' => $organisationId,
            'product' => $productId,
            'private_group' => $privateGroupId,
        ], fn ($value) => filled($value));

        $relativeUrl = URL::signedRoute($routeName, $parameters, null, false);
        if ($productId !== null) {
            return $this->productUrls->campaignLink((string) $productId, $relativeUrl);
        }

        if ($organisationId !== null) {
            $domain = $this->domains->resolveOrganisationDomain((string) $organisationId, 'campaign_link');
            if ($domain) {
                return config('platform.domain.platform_scheme', 'https').'://'.$domain.$relativeUrl;
            }
        }

        return URL::signedRoute($routeName, $parameters);
    }

    private function privateGroupId(Campaign $campaign): ?int
    {
        $target = $campaign->audiences()->with('targetable')->first()?->targetable;
        $group = $target instanceof SubscriberGroup ? $target
            : ($target instanceof SubscriberSubGroup ? $target->group : null);

        return $group?->isPrivateAudience() ? (int) $group->getKey() : null;
    }

    private function organisationId(Campaign|Organisation|string|int|null $productContext, ?string $collectionHandle, ?int $productId): ?int
    {
        if ($productContext instanceof Organisation) {
            return (int) $productContext->getKey();
        }
        if ($productContext instanceof Campaign && $productContext->organisation_id) {
            return (int) $productContext->organisation_id;
        }

        if ($productId !== null) {
            return Product::query()->whereKey($productId)->value('organisation_id');
        }

        $handle = $collectionHandle ?: (is_string($productContext) ? $productContext : null);

        return $handle ? Organisation::query()->where('primary_collection_handle', $handle)->value('id') : null;
    }

    private function productId(Campaign|Organisation|string|int|null $productContext, ?string $collectionHandle): ?int
    {
        if ($productContext instanceof Organisation) {
            return null;
        }
        if ($productContext instanceof Campaign) {
            return $productContext->product_id ? (int) $productContext->product_id : null;
        }

        if (is_int($productContext)) {
            return Product::query()->whereKey($productContext)->value('id');
        }

        $key = is_string($productContext) && filled($productContext) ? trim($productContext) : $collectionHandle;
        if (! $key) {
            return null;
        }

        if (ctype_digit($key)) {
            return Product::query()->whereKey((int) $key)->value('id');
        }

        if ($productContext !== null) {
            $bySlug = Product::query()->where('slug', $key)
                ->when($collectionHandle, fn ($query) => $query->where('primary_collection_handle', $collectionHandle))
                ->value('id');
            if ($bySlug) {
                return (int) $bySlug;
            }
        }

        $matches = Product::query()->where('primary_collection_handle', $key)->limit(2)->pluck('id');

        return $matches->count() === 1 ? (int) $matches->first() : null;
    }
}
