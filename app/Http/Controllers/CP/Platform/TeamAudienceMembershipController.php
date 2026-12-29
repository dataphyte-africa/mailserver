<?php

namespace App\Http\Controllers\CP\Platform;

use App\Models\Product;
use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use App\Services\Newsletter\GroupEngagementService;
use App\Services\Newsletter\NewsletterConsentHistory;
use App\Services\Platform\TeamProductAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeamAudienceMembershipController
{
    public function __construct(private readonly TeamProductAccess $access) {}

    public function index(Request $request, Product $product, int $audience)
    {
        $group = $this->audience($request, $product, $audience);
        $members = $this->memberships($product, $group)->orderBy('membership.id')
            ->simplePaginate(25, ['membership.id', 'subscribers.email', 'segments.name as preference']);

        return response()->view('platform.cp.team.members', compact('product', 'group', 'members'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, Product $product, int $audience, int $membership,
        GroupEngagementService $engagement, NewsletterConsentHistory $history)
    {
        DB::transaction(function () use ($request, $product, $audience, $membership, $engagement, $history) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $group = $this->audience($request, $product, $audience, lock: true);
            $member = $this->memberships($product, $group)->where('membership.id', $membership)->lockForUpdate()
                ->first(['membership.subscriber_id', 'membership.subscriber_sub_group_id']);
            abort_unless($member, 404);

            DB::table('subscriber_sub_group')->where('id', $membership)->update(['unsubscribed_at' => now()]);
            $subscriber = Subscriber::findOrFail($member->subscriber_id);
            $engagement->sync($subscriber, $group);
            $history->record($subscriber, $group->organisation_id, 'team_preference_removed', [
                'product_id' => $product->id,
                'group_id' => $group->id,
                'removed' => [$member->subscriber_sub_group_id],
                'operator_id' => $request->user()->getAuthIdentifier(),
            ]);
        }, 3);

        return redirect()->route('team.members.index', [$product, $audience])
            ->with('success', 'Subscriber removed from this preference.');
    }

    private function audience(Request $request, Product $product, int $audience, bool $lock = false): SubscriberGroup
    {
        $grant = $this->access->assignment($request->user(), $product, $lock);
        abort_unless($this->access->allows($grant, 'audiences.manage_memberships'), 403);
        $groups = $this->access->audiences($product)->whereKey($audience);

        return ($lock ? $groups->lockForUpdate() : $groups)->firstOrFail();
    }

    private function memberships(Product $product, SubscriberGroup $group): Builder
    {
        return DB::table('subscriber_sub_group as membership')
            ->join('subscriber_sub_groups as segments', 'segments.id', '=', 'membership.subscriber_sub_group_id')
            ->join('subscribers', 'subscribers.id', '=', 'membership.subscriber_id')
            ->where('segments.subscriber_group_id', $group->id)
            ->whereIn('segments.subscriber_group_id', $this->access->audiences($product)->select('id'))
            ->where('segments.purpose', 'preference')
            ->whereNull('segments.archived_at')->whereNull('membership.unsubscribed_at')
            ->where('subscribers.status', 'active')
            ->whereNotExists(fn ($optOut) => $optOut->select('subscriber_id')->from('organisation_subscriber_opt_outs')
                ->where('organisation_id', $group->organisation_id)->whereColumn('subscriber_id', 'membership.subscriber_id'));
    }
}
