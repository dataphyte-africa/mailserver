<?php

namespace App\Http\Controllers\CP\Platform;

use App\Services\Newsletter\CampaignSenderAuthorization;
use App\Jobs\Newsletter\DispatchCampaignJob;
use App\Models\Product;
use App\Services\Platform\EditorCampaignDelivery;
use App\Services\Platform\OrganisationTeam;
use App\Services\Platform\TeamProductAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EditorCampaignController
{
    public function draft(Request $request, Product $product, TeamProductAccess $access)
    {
        DB::transaction(function () use ($request, $product, $access) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $grant = $access->assignment($request->user(), $product, lock: true);
            abort_unless($access->allows($grant, 'campaigns.deliver'), 403);
            $data = $request->validate(['entry' => 'required|uuid', 'group' => 'required|integer',
                'name' => 'required|string|max:255', 'subject' => 'required|string|max:255']);
            $entry = $access->entries($product)->whereKey($data['entry'])->lockForUpdate()->firstOrFail();
            $group = $access->audiences($product)->whereKey($data['group'])->lockForUpdate()->firstOrFail();
            $campaign = $product->campaigns()->create([
                'organisation_id' => $product->organisation_id, 'collection' => $product->primary_collection_handle,
                'entry_id' => $entry->id, 'audience_scope' => 'product_public', 'name' => $data['name'],
                'subject' => $data['subject'], 'status' => 'draft', 'created_by' => $request->user()->id(),
            ]);
            $campaign->audiences()->create(['targetable_type' => $group->getMorphClass(), 'targetable_id' => $group->id, 'send_to_all' => true]);
        });

        return redirect()->route('team.product', $product);
    }

    public function deliver(Request $request, Product $product, int $record, TeamProductAccess $access, EditorCampaignDelivery $delivery)
    {
        DB::transaction(function () use ($request, $product, $record, $access, $delivery) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $grant = $access->assignment($request->user(), $product, lock: true);
            abort_unless($access->allows($grant, 'campaigns.deliver'), 403);
            $data = $request->validate(['confirm' => 'required|accepted', 'group' => 'required|integer',
                'from_email' => 'sometimes|nullable|email|max:255',
                'action' => 'required|in:send,schedule', 'scheduled_at' => 'exclude_unless:action,schedule|required|date_format:Y-m-d\\TH:i|after:now']);
            $campaign = $access->campaigns($product)->whereKey($record)->lockForUpdate()->firstOrFail();
            abort_unless($campaign->status === 'draft' && ! $campaign->sends()->exists(), 409);
            if (array_key_exists('from_email', $data)) {
                $campaign->from_email = $data['from_email'];
            }
            app(CampaignSenderAuthorization::class)->validate($campaign);
            $campaign->team_delivery = [
                'actor' => $request->user()->id(),
                'grant' => $grant->grant_id,
                'invitation' => $grant->authorizing_invitation_id,
                'entry' => $campaign->entry_id,
                'group' => (int) $data['group'],
                'subject' => $campaign->subject,
                'sender' => $campaign->sender(),
            ];
            abort_unless($delivery->eligible($campaign), 422, 'Choose the saved audience and publish its issue before sending.');
            $campaign->status = 'scheduled';
            $campaign->scheduled_at = $data['action'] === 'send' ? now() : Carbon::parse($data['scheduled_at']);
            $campaign->save();
            app(OrganisationTeam::class)->audit($request->user(), $product->organisation_id, $product->id, (string) $record,
                'campaign_'.$data['action'], ['status' => 'draft'], ['group' => $data['group'], 'scheduled_at' => $campaign->scheduled_at]);
            if ($data['action'] === 'send') {
                DispatchCampaignJob::dispatch($campaign->id)->onQueue('campaigns')->afterCommit();
            }
        });

        return redirect()->route('team.product', $product);
    }
}
