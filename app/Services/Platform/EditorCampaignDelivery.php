<?php

namespace App\Services\Platform;

use App\Models\Campaign;
use App\Models\Product;
use App\Models\SubscriberGroup;
use Illuminate\Support\Facades\DB;
use Statamic\Facades\Entry;
use Statamic\Facades\User;

class EditorCampaignDelivery
{
    public function __construct(private TeamProductAccess $access) {}

    // Workers use the same product, content and audience checks as the original confirmation.
    public function eligible(Campaign $campaign): bool
    {
        $authorization = $campaign->team_delivery;
        if (! config('platform.organisation_team_enabled') || ! is_array($authorization)
            || ! isset($authorization['actor'], $authorization['grant'], $authorization['invitation'], $authorization['entry'],
                $authorization['group'], $authorization['subject'], $authorization['sender'])) {
            return false;
        }
        $product = Product::whereKey($campaign->product_id)->where('organisation_id', $campaign->organisation_id)
            ->where('status', 'active')->whereHas('organisation', fn ($query) => $query->where('status', 'active'))->first();
        if (! $product || $campaign->audience_scope !== 'product_public' || $campaign->collection !== $product->primary_collection_handle
            || $campaign->entry_id !== $authorization['entry'] || $campaign->subject !== $authorization['subject']
            || $campaign->sender() != $authorization['sender']) {
            return false;
        }
        $grant = DB::table('team_product_grants as grants')->join('users', 'users.id', '=', 'grants.user_id')
            ->where('grants.id', $authorization['grant'])->where('grants.role', OrganisationTeam::EDITOR)
            ->where('grants.authorizing_invitation_id', $authorization['invitation'])
            ->whereNotExists(fn ($query) => $query->select('id')->from('organisation_user_scope')
                ->whereColumn('user_id', 'grants.user_id')->whereColumn('organisation_id', 'grants.organisation_id')
                ->where('status', 'active'))
            ->where('grants.active', true)->where('grants.organisation_id', $product->organisation_id)
            ->where('grants.product_id', $product->id)->where('users.statamic_user_id', $authorization['actor'])->exists();
        if (! $grant || ! User::find($authorization['actor']) || ! $this->access->entries($product)
            ->whereKey($campaign->entry_id)->where('published', true)->exists()
            || Entry::find($campaign->entry_id)?->status() !== 'published') {
            return false;
        }
        $rows = $campaign->audiences()->limit(2)->get();
        $campaign->setRelation('audiences', $rows);
        $row = $rows->first();

        return $rows->count() === 1 && $row->send_to_all && $row->targetable_type === (new SubscriberGroup)->getMorphClass()
            && (int) $row->targetable_id === (int) $authorization['group']
            && $this->access->audiences($product)->whereKey($row->targetable_id)->exists();
    }
}
