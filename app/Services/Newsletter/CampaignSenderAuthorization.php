<?php

namespace App\Services\Newsletter;

use App\Models\Campaign;
use App\Models\Organisation;
use App\Models\Product;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CampaignSenderAuthorization
{
    public const MESSAGE = 'The campaign From address is not approved for its organisation. Choose an approved address before sending.';

    public function allows(Campaign $campaign): bool
    {
        $organisation = $campaign->organisation;
        if (! $organisation || ($campaign->product_id && $campaign->product?->organisation_id != $organisation->id)) {
            return false;
        }

        $address = filled($campaign->from_email) ? $campaign->from_email : $campaign->sender()['from_email'];

        return in_array($address, $this->approvedAddresses($organisation), true);
    }

    public function approvedAddresses(Organisation $organisation): array
    {
        $approved = config('newsletter.organisation_from_addresses', [])[$organisation->id] ?? [];
        $approved = is_array($approved) ? $approved : [];
        // Multiple publishers can share a collection. Its default belongs to the configured owner.
        $collection = $organisation->primary_collection_handle;
        $configured = config('newsletter.collections', [])[$collection] ?? [];
        if (($configured['organisation_slug'] ?? null) === $organisation->slug) {
            $approved[] = $configured['from_email'] ?? null;
        }

        return collect($approved)
            ->filter(fn ($value) => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL))
            ->uniqueStrict()->values()->all();
    }

    public function validate(Campaign $campaign): void
    {
        if (! $this->allows($campaign)) {
            throw ValidationException::withMessages(['from_email' => self::MESSAGE]);
        }
    }

    public function validateForProduct(Product $product, ?string $from): void
    {
        $campaign = new Campaign(['collection' => $product->primary_collection_handle, 'from_email' => $from]);
        $this->validate($campaign->setRelation('organisation', $product->organisation));
    }

    public function failPendingDispatch(Campaign $campaign): void
    {
        Campaign::whereKey($campaign->id)->where('status', $campaign->status)
            ->where('from_email', $campaign->from_email)->where('organisation_id', $campaign->organisation_id)
            ->where('collection', $campaign->collection)->update(['status' => 'failed']);
        Log::warning(self::MESSAGE, ['campaign_id' => $campaign->id, 'organisation_id' => $campaign->organisation_id]);
    }
}
