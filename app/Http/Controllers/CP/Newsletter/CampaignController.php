<?php

namespace App\Http\Controllers\CP\Newsletter;

use App\Services\Newsletter\CampaignSenderAuthorization;
use App\Exceptions\Newsletter\CampaignAudienceOwnershipException;
use App\Http\Controllers\Controller;
use App\Jobs\Newsletter\DispatchCampaignJob;
use App\Jobs\Newsletter\ResumeFailedCampaignSendsJob;
use App\Mail\NewsletterMailable;
use App\Models\Campaign;
use App\Models\CampaignAudience;
use App\Models\SubscriberGroup;
use App\Models\SubscriberSubGroup;
use App\Services\Newsletter\CampaignAudienceOwnershipService;
use App\Services\Newsletter\CampaignSendRetryService;
use App\Services\Newsletter\CampaignWorkflowService;
use App\Services\Newsletter\CollectionRegistry;
use App\Services\Newsletter\CuratedRssStoriesService;
use App\Services\Newsletter\RssFeedService;
use App\Services\Newsletter\ScopedCampaignProductSelector;
use App\Services\Newsletter\ScopedSubscriberGroupProductSelector;
use App\Services\Newsletter\TemplateResolver;
use App\Services\Platform\CpOperatorScope;
use App\Support\Platform\Ownership\CampaignOwnershipWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;

class CampaignController extends Controller
{
    /* ------------------------------------------------------------------ */
    /* Index                                                                */
    /* ------------------------------------------------------------------ */

    public function index(Request $request, CpOperatorScope $scope)
    {
        $query = $scope->campaignQuery($request->user())
            ->orderByDesc('sent_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($collection = $request->input('collection')) {
            $query->where('collection', $collection);
        }

        $campaigns = $query->paginate(20)->withQueryString();

        return view('newsletter.cp.campaigns.index', [
            'campaigns'   => $campaigns,
            'collections' => $scope->isSuper($request->user())
                ? $this->collectionOptions()
                : array_intersect_key($this->collectionOptions(), array_flip(
                    \App\Models\Product::query()->whereKey($scope->productIds($request->user()))->pluck('primary_collection_handle')->all()
                )),
            'statuses'    => $this->statusOptions(),
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Create / Store                                                        */
    /* ------------------------------------------------------------------ */

    public function create(Request $request, ScopedCampaignProductSelector $products)
    {
        $collectionOptions = $this->collectionOptions();
        $scopedProducts = $products->productsFor($request->user())
            ->filter(fn ($product) => array_key_exists($product->primary_collection_handle, $collectionOptions))
            ->values();

        abort_if($scopedProducts->isEmpty(), 403, 'No active campaign product scope is available for this operator.');

        $scopedCollectionHandles = $scopedProducts
            ->pluck('primary_collection_handle')
            ->filter()
            ->all();

        return view('newsletter.cp.campaigns.create', [
            'products' => $scopedProducts,
            'profileFromAddresses' => $scopedProducts->mapWithKeys(fn ($product) => [$product->id => $product->organisation->default_from_email]),
            'approvedFromAddresses' => $scopedProducts->mapWithKeys(fn ($product) => [
                $product->id => app(CampaignSenderAuthorization::class)->approvedAddresses($product->organisation),
            ]),
            'privateGroups' => app(ScopedSubscriberGroupProductSelector::class)->groupsFor($request->user())
                ->filter(fn ($group) => $group->isPrivateAudience() && ! $group->isArchived())
                ->load(['subGroups' => fn ($query) => $query->where('purpose', 'engagement')
                    ->whereNotIn('slug', ['rating-unsubscribed', 'rating-suppressed'])->whereNull('archived_at')]),
            'collections' => array_intersect_key($collectionOptions, array_flip($scopedCollectionHandles)),
            'collectionMeta' => $this->collectionMeta(),
            'subGroups'   => $this->subGroupTree($scopedProducts->modelKeys()),
            'entriesByProduct' => $this->entriesByProduct($scopedProducts),
        ]);
    }

    public function store(
        Request $request,
        ScopedCampaignProductSelector $products,
        CampaignOwnershipWriter $campaigns,
        CampaignAudienceOwnershipService $audiences,
        CampaignWorkflowService $workflow,
    ) {
        $data = $request->validate([
            'product_id'   => 'required|integer',
            'audience_scope' => 'nullable|in:product_public,organisation_private',
            'private_group_id' => 'required_if:audience_scope,organisation_private|nullable|integer',
            'name'         => 'required|string|max:255',
            'collection'   => 'required|' . $this->collectionValidationRule(),
            'entry_id'     => 'nullable|string',
            'subject'      => 'required|string|max:255',
            'from_name'    => 'nullable|string|max:255',
            'from_email'   => 'nullable|email|max:255',
            'reply_to'     => 'nullable|email|max:255',
            'send_to_all'  => 'nullable|boolean',
            'sub_groups'   => 'nullable|array',
            'sub_groups.*' => 'integer|exists:subscriber_sub_groups,id',
            'action'       => 'required|in:draft,schedule,send',
            'send_confirmation' => 'required_if:action,send,schedule|accepted_if:action,send,schedule',
            'scheduled_at' => 'required_if:action,schedule|nullable|date|after:now',
        ]);

        $product = $products->resolve(
            $request->user(),
            (int) $data['product_id'],
            $data['collection'],
        );

        if ($product === null) {
            throw ValidationException::withMessages([
                'product_id' => 'Select an active product in your scope that owns the chosen collection.',
            ]);
        }

        if ($data['action'] !== 'draft') {
            app(CampaignSenderAuthorization::class)->validateForProduct($product, $data['from_email'] ?? null);
        }
        $this->validateEntryForProduct($data['entry_id'] ?? null, $product);
        if (($data['audience_scope'] ?? 'product_public') === 'organisation_private'
            && in_array($data['action'], ['schedule', 'send'], true)
            && blank($data['entry_id'] ?? null)) {
            throw ValidationException::withMessages(['entry_id' => 'Select a content entry before scheduling or sending a private campaign.']);
        }

        try {
            $audience = ($data['audience_scope'] ?? 'product_public') === 'organisation_private'
                ? $audiences->validateForPrivate($product, (int) $data['private_group_id'], ! empty($data['send_to_all']), $data['sub_groups'] ?? [])
                : $audiences->validateForProduct($product, ! empty($data['send_to_all']), $data['sub_groups'] ?? []);
        } catch (CampaignAudienceOwnershipException $exception) {
            throw ValidationException::withMessages([
                $exception->input() => $exception->getMessage(),
            ]);
        }

        $status = $workflow->statusForAuthorAction($request->user(), $data['action']);

        $campaign = $campaigns->createForProduct($product, [
            'audience_scope' => $data['audience_scope'] ?? 'product_public',
            'name'         => $data['name'],
            'collection'   => $data['collection'],
            'entry_id'     => $data['entry_id'] ?? null,
            'subject'      => $this->normalizeSubjectText($data['subject']),
            'from_name'    => $this->blankToNull($data['from_name']  ?? null),
            'from_email'   => $this->blankToNull($data['from_email'] ?? null),
            'reply_to'     => $this->blankToNull($data['reply_to']   ?? null),
            'status'       => $status,
            'scheduled_at' => $data['action'] === 'schedule' ? $data['scheduled_at'] : null,
            'sent_at'      => null,
            'created_by'   => (string) $request->user()->getAuthIdentifier(),
        ]);

        $audiences->replace($campaign, $audience);

        if ($data['action'] === 'send') {
            DispatchCampaignJob::dispatch($campaign->id)->onQueue('campaigns');
            $this->markCampaignAsQueuedForDispatch($campaign);

            return redirect(cp_route('newsletter.campaigns.show', $campaign))
                ->with('success', 'Campaign is being dispatched.');
        }

        return redirect(cp_route('newsletter.campaigns.show', $campaign))
            ->with('success', $data['action'] === 'schedule'
                ? 'Campaign scheduled for ' . $campaign->scheduled_at->format('M j, Y g:i A') . '.'
                : 'Campaign saved as draft.'
            );
    }

    /* ------------------------------------------------------------------ */
    /* Show                                                                  */
    /* ------------------------------------------------------------------ */

    public function show(Request $request, Campaign $campaign)
    {
        $campaign->load('audiences.targetable');

        $stats = $campaign->stats();
        $stats['retryable_failed'] = app(CampaignSendRetryService::class)->countRetryableFailures($campaign->id);

        $entry = $campaign->entry_id
            ? Entry::find($campaign->entry_id)
            : null;

        [$sort, $direction] = $this->resolveSendSort($request);

        $sends = $this->buildSortedSendsQuery($campaign, $sort, $direction)
            ->with('subscriber');

        $sends = $sends
            ->paginate(20)
            ->withQueryString();

        return view('newsletter.cp.campaigns.show', compact('campaign', 'stats', 'entry', 'sends', 'sort', 'direction'));
    }

    public function exportSends(Request $request, Campaign $campaign)
    {
        [$sort, $direction] = $this->resolveSendSort($request);

        $filename = sprintf(
            '%s-sends-%s.csv',
            Str::slug($campaign->name ?: 'campaign'),
            now()->format('Ymd-His')
        );

        $headers = [
            'Subscriber Name',
            'Subscriber Email',
            'Status',
            'Sent At',
            'Opened At',
            'Clicked At',
            'Synced At',
            'Transaction ID',
            'Bounce Reason',
        ];

        return response()->streamDownload(function () use ($campaign, $sort, $direction, $headers) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $headers, ',', '"', '\\');

            $this->buildSortedSendsQuery($campaign, $sort, $direction)
                ->with('subscriber')
                ->chunk(500, function ($sends) use ($handle) {
                    foreach ($sends as $send) {
                        $subscriber = $send->subscriber;

                        fputcsv($handle, [
                            $subscriber ? trim((string) $subscriber->full_name) : '',
                            $subscriber?->email ?? '',
                            $send->status,
                            $send->sent_at?->toDateTimeString() ?? '',
                            $send->opened_at?->toDateTimeString() ?? '',
                            $send->clicked_at?->toDateTimeString() ?? '',
                            $send->synced_at?->toDateTimeString() ?? '',
                            $send->elastic_email_transaction_id ?? '',
                            $send->bounce_reason ?? '',
                        ], ',', '"', '\\');
                    }
                });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Edit / Update                                                         */
    /* ------------------------------------------------------------------ */

    public function edit(
        Request $request,
        Campaign $campaign,
        ScopedCampaignProductSelector $products,
        CampaignAudienceOwnershipService $audiences,
    )
    {
        $product = $products->resolveCampaign($request->user(), $campaign);

        if ($product === null && $this->isSuper($request) && $this->campaignNeedsOwnership($campaign)) {
            return $this->assignProductForm($request, $campaign, $products);
        }

        abort_if($product === null, 403, 'Campaign is outside your active product scope.');
        abort_if(! in_array($campaign->status, ['draft', 'in_review', 'changes_requested', 'approved', 'scheduled'], true), 403, 'Only unsent campaigns can be edited.');

        $collectionOptions = $this->collectionOptions();
        $collectionHandle = $product->primary_collection_handle;

        abort_if(
            ! array_key_exists($collectionHandle, $collectionOptions),
            403,
            'Campaign product collection is unavailable.'
        );

        try {
            $audience = $campaign->audience_scope === 'organisation_private'
                ? $audiences->validatePersistedForPrivate($campaign, $product)
                : $audiences->validatePersistedForProduct($campaign, $product);
        } catch (CampaignAudienceOwnershipException) {
            abort(403, 'Campaign audience ownership is invalid.');
        }

        return view('newsletter.cp.campaigns.edit', [
            'campaign'            => $campaign,
            'product'             => $product,
            'collectionHandle'    => $collectionHandle,
            'collections'         => [$collectionHandle => $collectionOptions[$collectionHandle]],
            'collectionMeta'      => $this->collectionMeta(),
            'subGroups'           => $this->subGroupTree([$product->getKey()]),
            'privateGroups' => app(ScopedSubscriberGroupProductSelector::class)->groupsFor($request->user())
                ->filter(fn ($group) => $group->isPrivateAudience()
                    && ! $group->isArchived()
                    && (int) $group->organisation_id === (int) $product->organisation_id)
                ->load(['subGroups' => fn ($query) => $query->where('purpose', 'engagement')
                    ->whereNotIn('slug', ['rating-unsubscribed', 'rating-suppressed'])->whereNull('archived_at')]),
            'selectedPrivateGroupId' => $audience->group?->getKey() ?? $audience->subGroups->first()?->subscriber_group_id,
            'entries'             => $this->allEntries([$collectionHandle], $product),
            'selectedSubGroupIds' => $audience->subGroups->modelKeys(),
            'sendToAll'           => $audience->sendsToAll(),
        ]);
    }

    public function assignProductForm(
        Request $request,
        Campaign $campaign,
        ScopedCampaignProductSelector $products,
    ) {
        abort_unless($this->isSuper($request), 403, 'Only a super admin can repair legacy campaign ownership.');
        abort_unless($this->campaignNeedsOwnership($campaign), 403, 'Campaign already has product ownership.');

        $eligibleProducts = $products->productsFor($request->user())
            ->filter(fn ($product) => $product->primary_collection_handle === $campaign->collection)
            ->values();

        return view('newsletter.cp.campaigns.assign-product', [
            'campaign' => $campaign,
            'products' => $eligibleProducts,
        ]);
    }

    public function assignProduct(
        Request $request,
        Campaign $campaign,
        ScopedCampaignProductSelector $products,
        CampaignOwnershipWriter $campaigns,
    ) {
        abort_unless($this->isSuper($request), 403, 'Only a super admin can repair legacy campaign ownership.');
        abort_unless($this->campaignNeedsOwnership($campaign), 403, 'Campaign already has product ownership.');

        $data = $request->validate([
            'product_id' => 'required|integer',
        ]);

        $product = $products->resolve(
            $request->user(),
            (int) $data['product_id'],
            (string) $campaign->collection,
        );

        if ($product === null) {
            throw ValidationException::withMessages([
                'product_id' => 'Select an active product that owns this campaign collection.',
            ]);
        }

        $campaigns->updateForProduct($product, $campaign, []);

        return redirect(cp_route('newsletter.campaigns.edit', $campaign))
            ->with('success', 'Campaign product ownership assigned. You can now edit the campaign.');
    }

    public function update(
        Request $request,
        Campaign $campaign,
        ScopedCampaignProductSelector $products,
        CampaignOwnershipWriter $campaigns,
        CampaignAudienceOwnershipService $audiences,
        CampaignWorkflowService $workflow,
    ) {
        $product = $products->resolveCampaign($request->user(), $campaign);

        abort_if($product === null, 403, 'Campaign is outside your active product scope.');
        $workflow->assertCanEdit($campaign);

        $data = $request->validate([
            'name'         => 'required|string|max:255',
            'private_group_id' => 'nullable|integer',
            'collection'   => 'required|' . $this->collectionValidationRule(),
            'entry_id'     => 'nullable|string',
            'subject'      => 'required|string|max:255',
            'from_name'    => 'nullable|string|max:255',
            'from_email'   => 'nullable|email|max:255',
            'reply_to'     => 'nullable|email|max:255',
            'send_to_all'  => 'nullable|boolean',
            'sub_groups'   => 'nullable|array',
            'sub_groups.*' => 'integer|exists:subscriber_sub_groups,id',
            'action'       => 'required|in:draft,schedule,send',
            'send_confirmation' => 'required_if:action,send,schedule|accepted_if:action,send,schedule',
            'scheduled_at' => 'required_if:action,schedule|nullable|date|after:now',
        ]);

        $product = $products->resolveCampaign(
            $request->user(),
            $campaign,
            $data['collection'],
        );

        if ($product === null) {
            throw ValidationException::withMessages([
                'collection' => 'The campaign collection must remain inside its active product scope.',
            ]);
        }

        if (! array_key_exists('from_email', $data)) {
            $data['from_email'] = $campaign->from_email;
        }
        if ($data['action'] !== 'draft') {
            app(CampaignSenderAuthorization::class)->validateForProduct($product, $data['from_email'] ?? null);
        }
        $this->validateEntryForProduct($data['entry_id'] ?? null, $product);
        if ($campaign->audience_scope === 'organisation_private'
            && in_array($data['action'], ['schedule', 'send'], true)
            && blank($data['entry_id'] ?? null)) {
            throw ValidationException::withMessages(['entry_id' => 'Select a content entry before scheduling or sending a private campaign.']);
        }

        try {
            $audience = $campaign->audience_scope === 'organisation_private'
                ? $audiences->validateForPrivate($product, (int) ($data['private_group_id'] ?? 0), ! empty($data['send_to_all']), $data['sub_groups'] ?? [])
                : $audiences->validateForProduct($product, ! empty($data['send_to_all']), $data['sub_groups'] ?? []);
        } catch (CampaignAudienceOwnershipException $exception) {
            throw ValidationException::withMessages([
                $exception->input() => $exception->getMessage(),
            ]);
        }

        $status = $workflow->statusForAuthorAction($request->user(), $data['action'], $campaign);

        $campaign = DB::transaction(function () use ($campaign, $campaigns, $product, $data, $status, $audiences, $audience) {
            $campaign = $campaigns->updateForProduct($product, $campaign, [
                'name'         => $data['name'],
                'collection'   => $data['collection'],
                'entry_id'     => $data['entry_id'] ?? null,
                'subject'      => $this->normalizeSubjectText($data['subject']),
                'from_name'    => $this->blankToNull($data['from_name']  ?? null),
                'from_email'   => $this->blankToNull($data['from_email'] ?? null),
                'reply_to'     => $this->blankToNull($data['reply_to']   ?? null),
                'status'       => $status,
                'scheduled_at' => $data['action'] === 'schedule' ? $data['scheduled_at'] : null,
                'sent_at'      => null,
            ]);

            $audiences->replace($campaign, $audience);

            return $campaign;
        });

        if ($data['action'] === 'send') {
            DispatchCampaignJob::dispatch($campaign->id)->onQueue('campaigns');
            $this->markCampaignAsQueuedForDispatch($campaign);

            return redirect(cp_route('newsletter.campaigns.show', $campaign))
                ->with('success', 'Campaign is being dispatched.');
        }

        return redirect(cp_route('newsletter.campaigns.show', $campaign))
            ->with('success', 'Campaign updated.');
    }

    /* ------------------------------------------------------------------ */
    /* Destroy                                                              */
    /* ------------------------------------------------------------------ */

    public function destroy(Campaign $campaign)
    {
        abort_if(
            in_array($campaign->status, ['sending', 'sent', 'partial']),
            403,
            'Cannot delete a campaign that has been sent or is currently sending.'
        );

        $campaign->delete();

        return redirect(cp_route('newsletter.campaigns.index'))
            ->with('success', 'Campaign deleted.');
    }

    /* ------------------------------------------------------------------ */
    /* Cancel Scheduled                                                     */
    /* ------------------------------------------------------------------ */

    public function cancel(Campaign $campaign, CampaignWorkflowService $workflow)
    {
        $workflow->assertCanCancelSchedule($campaign);

        $campaign->update(['status' => 'draft', 'scheduled_at' => null]);

        return redirect(cp_route('newsletter.campaigns.show', $campaign))
            ->with('success', 'Campaign moved back to draft.');
    }

    public function requestChanges(Request $request, Campaign $campaign, CampaignWorkflowService $workflow)
    {
        $workflow->assertCanRequestChanges($request->user(), $campaign);

        $campaign->update([
            'status' => CampaignWorkflowService::CHANGES_REQUESTED,
        ]);

        return redirect(cp_route('newsletter.campaigns.show', $campaign))
            ->with('success', 'Campaign returned for changes.');
    }

    public function approve(Request $request, Campaign $campaign, CampaignWorkflowService $workflow)
    {
        $workflow->assertCanApprove($request->user(), $campaign);

        $campaign->update([
            'status' => CampaignWorkflowService::APPROVED,
        ]);

        return redirect(cp_route('newsletter.campaigns.show', $campaign))
            ->with('success', 'Campaign approved for scheduling or send.');
    }

    /* ------------------------------------------------------------------ */
    /* Reset Stuck Campaign to Draft                                       */
    /* ------------------------------------------------------------------ */

    public function resetToDraft(Campaign $campaign, CampaignWorkflowService $workflow)
    {
        $workflow->assertCanReset($campaign);

        $campaign->update(['status' => 'draft', 'sent_at' => null]);

        return redirect(cp_route('newsletter.campaigns.show', $campaign))
            ->with('success', 'Campaign reset to draft — you can send it again.');
    }

    /* ------------------------------------------------------------------ */
    /* Send Now (from show/draft)                                           */
    /* ------------------------------------------------------------------ */

    public function send(Campaign $campaign, Request $request, CampaignWorkflowService $workflow)
    {
        $request->validate(['send_confirmation' => 'required|accepted']);
        if ($campaign->audience_scope === 'organisation_private') {
            $product = app(ScopedCampaignProductSelector::class)->resolveCampaign($request->user(), $campaign);
            abort_unless($product !== null, 403);
            abort_if(blank($campaign->entry_id), 422, 'Select a content entry before sending a private campaign.');
            $this->validateEntryForProduct($campaign->entry_id, $product);
        }
        $workflow->assertCanSend($request->user(), $campaign);
        app(CampaignSenderAuthorization::class)->validate($campaign);

        if ($campaign->status !== 'draft') {
            $campaign->update(['status' => 'draft', 'scheduled_at' => null]);
        }

        DispatchCampaignJob::dispatch($campaign->id)->onQueue('campaigns');
        $this->markCampaignAsQueuedForDispatch($campaign);

        return redirect(cp_route('newsletter.campaigns.show', $campaign))
            ->with('success', 'Campaign is being dispatched to the queue.');
    }

    public function retryFailed(string $campaign)
    {
        $retryService = app(CampaignSendRetryService::class);
        $campaignId = (int) $campaign;
        $campaign = Campaign::findOrFail($campaignId);
        $retryable = $retryService->countRetryableFailures($campaignId);

        if ($retryable === 0) {
            return redirect(cp_route('newsletter.campaigns.show', $campaignId))
                ->with('error', 'No retryable failed sends were found for this campaign.');
        }

        app(CampaignSenderAuthorization::class)->validate($campaign);
        ResumeFailedCampaignSendsJob::dispatch($campaignId)->onQueue('campaigns');

        return redirect(cp_route('newsletter.campaigns.show', $campaignId))
            ->with('success', "Queued {$retryable} retryable failed sends for resend.");
    }

    /* ------------------------------------------------------------------ */
    /* Browser Preview                                                     */
    /* ------------------------------------------------------------------ */

    public function preview(Campaign $campaign)
    {
        $entry    = $campaign->entry_id ? Entry::find($campaign->entry_id) : null;
        $settings = $this->campaignNewsletterSettings();
        $sender   = $campaign->sender();
        $previewSubscriber = new \App\Models\Subscriber([
            'email' => '[email@example.com]',
            'first_name' => '[First Name]',
            'last_name' => '[Last Name]',
            'status' => 'active',
            'confirmation_token' => (string) Str::uuid(),
        ]);

        $collection      = $campaign->collection ?? '';
        $organisation    = $campaign->organisation;
        $collectionKey   = str_replace('_newsletters', '', $collection);
        $footerPartial   = 'emails.partials.' . str_replace('_', '-', $collectionKey) . '.footer';
        $collectionConfig = config("newsletter.collections.{$collection}", []);
        $collectionLogo  = $this->campaignAssetUrl($settings["{$collectionKey}_logo"] ?? null)
            ?: ($organisation?->logo_path ? app(\App\Services\Newsletter\NewsletterBanner::class)->availableUrl(url(\Illuminate\Support\Facades\Storage::disk('public')->url($organisation->logo_path))) : null);
        $headerColor     = $settings["{$collectionKey}_brand_color"]
                            ?? $organisation?->brand_primary_color
                            ?? config("newsletter.collections.{$collection}.brand_color", '#1a1a2e');
        $footerConfig = $collectionConfig['footer'] ?? [];
        if ($organisation?->social_links) {
            $footerConfig['social_links'] = $organisation->social_links;
        }
        if ($organisation && ($organisation->addresses !== null || $organisation->postal_address)) {
            $footerConfig['offices'] = $organisation->publicAddresses();
        }
        if ($organisation?->website_url) {
            $footerConfig['website_url'] = $organisation->website_url;
        }
        if ($organisation?->brand_secondary_color) {
            $footerConfig['secondary_color'] = $organisation->brand_secondary_color;
        }

        $template = app(TemplateResolver::class)->resolve($entry, $collection);

        $heroUrl    = app(\App\Services\Newsletter\NewsletterBanner::class)->imageUrl($entry?->get('hero_image_override_url'))
            ?: $this->campaignAssetUrl($entry?->get('hero_image'))
            ?: app(\App\Services\Newsletter\NewsletterBanner::class)->defaultUrl($campaign->product, $organisation);

        $rawContent = $entry?->get('content') ?? '<p><em>(No content yet — link an entry to this campaign.)</em></p>';
        $previewMailable = new NewsletterMailable($campaign, $previewSubscriber, 'preview');
        $content = $previewMailable->prepareCampaignContent($rawContent, [
                'utm_source' => 'newsletter',
                'utm_medium' => 'email',
                'utm_campaign' => 'preview',
            ]);
        $marinaMaitamaSections = $previewMailable->extractDualPerspectiveSections($content);
        $rssFeedUrl = $entry?->get('rss_feed_url');
        $rssItemLimit = (int) ($entry?->get('rss_item_limit') ?: 6);
        $rssItems = app(RssFeedService::class)->items(
            is_string($rssFeedUrl) ? $rssFeedUrl : null,
            $rssItemLimit,
        );
        $curatedRss = app(CuratedRssStoriesService::class)->preparedItems($entry, $rssItems);
        $relatedRssFeedUrl = $entry?->get('related_rss_feed_url');
        $relatedRssItemLimit = (int) ($entry?->get('related_rss_item_limit') ?: 4);
        $recommendedRssFeedUrl = $entry?->get('recommended_rss_feed_url');
        $recommendedRssItemLimit = (int) ($entry?->get('recommended_rss_item_limit') ?: 4);
        $feedStories = app(CuratedRssStoriesService::class);
        $relatedRssItems = $feedStories->preparedList(
            $entry,
            'related_rss_items',
            app(RssFeedService::class)->items(
                is_string($relatedRssFeedUrl) ? $relatedRssFeedUrl : null,
                $relatedRssItemLimit,
            ),
            $relatedRssItemLimit,
        );
        $recommendedRssItems = $feedStories->preparedList(
            $entry,
            'recommended_rss_items',
            app(RssFeedService::class)->items(
                is_string($recommendedRssFeedUrl) ? $recommendedRssFeedUrl : null,
                $recommendedRssItemLimit,
            ),
            $recommendedRssItemLimit,
        );
        $byline = $entry?->get('byline') ?: $entry?->get('author');

        $html = view($template, [
            'entryTitle'           => $entry?->get('title') ?? $campaign->name,
            'productName'         => $campaign->product?->name ?? $organisation?->name,
            'subject'             => $this->normalizeSubjectText($campaign->subject ?? '(No subject)'),
            'preheader'           => $entry?->get('preheader') ?? '',
            'heroImageUrl'        => $heroUrl,
            'heroImageLinkUrl'    => app(\App\Services\Newsletter\NewsletterBanner::class)->linkUrl($entry?->get('hero_image_link_url')),
            'content'             => $content,
            'introContent'        => $marinaMaitamaSections['intro_html'],
            'marinaContent'       => $marinaMaitamaSections['marina_html'],
            'maitamaContent'      => $marinaMaitamaSections['maitama_html'],
            'highlightStat'       => $entry?->get('highlight_stat') ?? '',
            'highlightStatLabel'  => $entry?->get('highlight_stat_label') ?? '',
            'dataPoints'          => collect($entry?->get('data_points') ?? [])
                ->filter(fn ($item) => ($item['enabled'] ?? true) !== false)
                ->values()
                ->all(),
            'accountabilityQuestion' => $entry?->get('accountability_question') ?? '',
            'insightBlockItems'   => collect($entry?->get('insight_block_items') ?? [])
                ->filter(fn ($item) => ($item['enabled'] ?? true) !== false)
                ->values()
                ->all(),
            'tableOfContentsItems' => collect($entry?->get('table_of_contents_items') ?? [])
                ->filter(fn ($item) => ($item['enabled'] ?? true) !== false)
                ->values()
                ->all(),
            'author'              => is_string($byline) && trim($byline) !== '' ? $byline : $sender['from_name'],
            'fromName'            => $sender['from_name'],
            'sentDate'            => now()->format('F j, Y'),
            'collectionLogo'      => $collectionLogo,
            'headerColor'         => $headerColor,
            'subscribeBannerImage' => $campaign->product?->subscribe_banner_image,
            'subscribeBannerLink' => $campaign->product?->subscribe_banner_link,
            'footerConfig'        => $footerConfig,
            'footerPartial'       => $footerPartial,
            'foundationCtaText'   => $entry?->get('cta_text') ?? null,
            'foundationCtaUrl'    => $entry?->get('cta_url') ?? null,
            'unsubscribeUrl'      => '#',
            'preferencesUrl'      => '#',
            'subscriberFirstName' => '[First Name]',
            'subscriberLastName'  => '[Last Name]',
            'subscriberFullName'  => '[Full Name]',
            'subscriberEmail'     => '[email@example.com]',
            'pocketIntelligenceTitle' => $entry?->get('travel_intelligence_title') ?? '',
            'pocketIntelligenceSubtitle' => $entry?->get('travel_intelligence_subtitle') ?? '',
            'pocketIntelligenceItems' => collect($entry?->get('travel_intelligence_items') ?? [])
                ->filter(fn ($item) => ($item['enabled'] ?? true) !== false)
                ->values()
                ->all(),
            'rssFeedUrl'          => $rssFeedUrl,
            'rssItems'            => $curatedRss['items'],
            'rssLeadItem'         => $curatedRss['lead'],
            'rssSecondaryItems'   => $curatedRss['secondary'],
            'relatedRssFeedUrl'   => $relatedRssFeedUrl,
            'relatedRssItems'     => $relatedRssItems,
            'recommendedRssFeedUrl' => $recommendedRssFeedUrl,
            'recommendedRssItems' => $recommendedRssItems,
        ])->render();

        $banner = '<div style="background:#1a73e8;color:#fff;padding:10px 20px;'
            . 'font-family:system-ui,sans-serif;font-size:13px;display:flex;'
            . 'align-items:center;justify-content:space-between;position:sticky;top:0;z-index:9999;">'
            . '<span>👁 Preview: <strong>' . e($campaign->name) . '</strong>'
            . ' &nbsp;·&nbsp; Product: <code style="background:rgba(255,255,255,.2);'
            . 'padding:1px 5px;border-radius:3px;">' . e($campaign->product?->name ?? $template) . '</code></span>'
            . '<span style="opacity:.8;font-size:12px;">Links disabled in preview</span>'
            . '</div>';

        return response($banner . $html)->header('Content-Type', 'text/html');
    }

    /* ------------------------------------------------------------------ */
    /* Test Send                                                            */
    /* ------------------------------------------------------------------ */

    public function testSend(Request $request, Campaign $campaign)
    {
        $request->validate(['email' => 'required|email']);

        app(CampaignSenderAuthorization::class)->validate($campaign);
        $email = $request->input('email');

        // Use an existing subscriber or a synthetic one
        $subscriber = \App\Models\Subscriber::where('email', $email)->first()
            ?? $this->syntheticSubscriber($email);

        try {
            Mail::to($email)->send(
                new NewsletterMailable($campaign, $subscriber, 'test-' . time(), false, true)
            );

            return redirect(cp_route('newsletter.campaigns.show', $campaign))
                ->with('success', "Test email sent to {$email}.");

        } catch (\Throwable $e) {
            return redirect(cp_route('newsletter.campaigns.show', $campaign))
                ->with('error', "Test send failed: {$e->getMessage()}");
        }
    }

    private function syntheticSubscriber(string $email): \App\Models\Subscriber
    {
        $s = new \App\Models\Subscriber([
            'email'              => $email,
            'first_name'         => 'Test',
            'last_name'          => 'Recipient',
            'status'             => 'active',
            'confirmation_token' => Str::uuid()->toString(),
        ]);
        $s->id = 0;
        return $s;
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    private function syncAudiences(Campaign $campaign, array $data): void
    {
        // Remove all existing audience rows for this campaign
        $campaign->audiences()->delete();

        if (! empty($data['send_to_all'])) {
            $group = SubscriberGroup::where('collection_handle', $data['collection'])->first()
                ?? SubscriberGroup::where('slug', $this->registry()->groupSlug($data['collection']))->first();

            if ($group) {
                CampaignAudience::create([
                    'campaign_id'      => $campaign->id,
                    'targetable_type'  => 'subscriber_group',
                    'targetable_id'    => $group->id,
                    'send_to_all'      => true,
                ]);
            }
            return;
        }

        foreach ($data['sub_groups'] ?? [] as $subGroupId) {
            CampaignAudience::create([
                'campaign_id'     => $campaign->id,
                'targetable_type' => 'subscriber_sub_group',
                'targetable_id'   => $subGroupId,
                'send_to_all'     => false,
            ]);
        }
    }

    private function markCampaignAsQueuedForDispatch(Campaign $campaign): void
    {
        Campaign::whereKey($campaign->id)->where('status', $campaign->status)->update([
            'status'       => 'sending',
            'sent_at'      => now(),
            'scheduled_at' => null,
        ]);
    }

    private function collectionOptions(): array
    {
        return $this->registry()->options();
    }

    private function collectionMeta(): array
    {
        return $this->registry()->meta();
    }

    private function collectionValidationRule(): string
    {
        return $this->registry()->validationRule();
    }

    private function statusOptions(): array
    {
        return [
            'draft'    => 'Draft',
            'scheduled' => 'Scheduled',
            'sending'  => 'Sending',
            'sent'     => 'Sent',
            'partial'  => 'Partial',
            'failed'   => 'Failed',
        ];
    }

    /**
     * @param  array<int, int>|null  $productIds
     */
    private function subGroupTree(?array $productIds = null): \Illuminate\Support\Collection
    {
        $query = SubscriberGroup::query()
            ->where('audience_scope', 'product_public')
            ->whereNotNull('product_id')
            ->whereHas('product', fn ($product) => $product
                ->whereColumn('products.organisation_id', 'subscriber_groups.organisation_id')
                ->whereColumn('products.primary_collection_handle', 'subscriber_groups.collection_handle'))
            ->whereNull('archived_at')
            ->with(['subGroups' => fn ($query) => $query->whereNull('archived_at')
                ->where('purpose', 'engagement')
                ->whereNotIn('slug', ['rating-unsubscribed', 'rating-suppressed'])]);

        if ($productIds !== null) {
            $query->ownedByProducts($productIds);
        }

        return $query->orderBy('name')->get();
    }

    /**
     * @param  array<int, string>|null  $collectionHandles
     */
    private function allEntries(?array $collectionHandles = null, ?\App\Models\Product $product = null): array
    {
        $entries = [];

        foreach ($collectionHandles ?? array_keys($this->collectionOptions()) as $collection) {
            $query = Entry::query()->where('collection', $collection);
            if ($product !== null) {
                $query->where('blueprint', $product->blueprint_handle);
            }
            $blueprints = app(CpOperatorScope::class)->blueprintHandlesForCollection(request()->user(), $collection);
            if ($blueprints !== null) {
                $query->whereIn('blueprint', $blueprints);
            }
            $collectionEntries = $query->orderBy('date', 'desc')->get()->unique(fn ($entry) => $entry->id());

            foreach ($collectionEntries as $entry) {
                $entries[$collection][] = [
                    'id'        => $entry->id(),
                    'title'     => $this->normalizeSubjectText($entry->get('title') ?: $entry->get('subject') ?: '(Untitled)'),
                    'subject'   => $this->normalizeSubjectText($entry->get('subject') ?? ''),
                    'date'      => optional($entry->date())->format('M j, Y') ?? '',
                    'blueprint' => $product?->name ?? $entry->blueprint()?->title() ?? $entry->blueprint()?->handle() ?? '',
                ];
            }
        }

        return $entries;
    }

    private function entriesByProduct(\Illuminate\Support\Collection $products): array
    {
        $entries = [];

        foreach ($products as $product) {
            $entries[$product->id] = [
                'name' => $product->organisation->name.' / '.$product->name,
                'organisation_id' => $product->organisation_id,
                'collection' => $product->primary_collection_handle,
                'entries' => Entry::query()
                    ->where('collection', $product->primary_collection_handle)
                    ->where('blueprint', $product->blueprint_handle)
                    ->orderBy('date', 'desc')
                    ->get()
                    ->unique(fn ($entry) => $entry->id())
                    ->map(fn ($entry) => [
                        'id' => $entry->id(),
                        'title' => $this->normalizeSubjectText($entry->get('title') ?: $entry->get('subject') ?: '(Untitled)'),
                        'subject' => $this->normalizeSubjectText($entry->get('subject') ?? ''),
                        'date' => optional($entry->date())->format('M j, Y') ?? '',
                    ])->values()->all(),
            ];
        }

        return $entries;
    }

    private function validateEntryForProduct(?string $entryId, \App\Models\Product $product): void
    {
        if (! filled($entryId)) {
            return;
        }

        $entry = Entry::find($entryId);
        if (! $entry || $entry->collectionHandle() !== $product->primary_collection_handle
            || (filled($product->blueprint_handle) && $entry->blueprint()?->handle() !== $product->blueprint_handle)) {
            throw ValidationException::withMessages([
                'entry_id' => 'Select an entry from the selected product blueprint.',
            ]);
        }
    }

    private function registry(): CollectionRegistry
    {
        return app(CollectionRegistry::class);
    }

    /** Convert empty string to null so optional sender fields don't trip NOT NULL (now nullable). */
    private function blankToNull(?string $value): ?string
    {
        return ($value === null || trim($value) === '') ? null : $value;
    }

    private function resolveSendSort(Request $request): array
    {
        $sort = $request->string('sort')->toString();
        $direction = strtolower($request->string('direction')->toString()) === 'asc' ? 'asc' : 'desc';

        $allowedSorts = [
            'status',
            'sent_at',
            'opened_at',
            'clicked_at',
            'synced_at',
            'elastic_email_transaction_id',
        ];

        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'sent_at';
            $direction = 'desc';
        }

        return [$sort, $direction];
    }

    private function buildSortedSendsQuery(Campaign $campaign, string $sort, string $direction)
    {
        $query = $campaign->sends();

        if (in_array($sort, ['sent_at', 'opened_at', 'clicked_at', 'synced_at'], true)) {
            $query
                ->orderByRaw("{$sort} IS NULL")
                ->orderBy($sort, $direction);
        } else {
            $query->orderBy($sort, $direction);
        }

        return $query;
    }

    private function normalizeSubjectText(?string $value): string
    {
        return html_entity_decode((string) ($value ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function isSuper(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && method_exists($user, 'isSuper') && $user->isSuper();
    }

    private function campaignNeedsOwnership(Campaign $campaign): bool
    {
        return $campaign->product_id === null || $campaign->organisation_id === null;
    }

    /** Fetch newsletter_settings GlobalSet, cached 1 hour (mirrors Mailable). */
    private function campaignNewsletterSettings(): array
    {
        return cache()->remember('newsletter_settings', 3600, function () {
            $set = GlobalSet::findByHandle('newsletter_settings');
            return $set ? ($set->inDefaultSite()?->data()?->toArray() ?? []) : [];
        });
    }

    /** Convert a Statamic asset path/object to a public URL (mirrors Mailable). */
    private function campaignAssetUrl(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        if (is_array($value)) {
            return $this->campaignAssetUrl(reset($value) ?: null);
        }

        if (is_object($value) && method_exists($value, 'value') && ! method_exists($value, 'url')) {
            return $this->campaignAssetUrl($value->value());
        }

        if (is_object($value) && method_exists($value, 'url')) {
            return $this->normalizeAssetUrl($value->url());
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                return null;
            }

            if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://') || str_starts_with($value, '//')) {
                return $this->normalizeAssetUrl($value);
            }

            if (str_starts_with($value, '/')) {
                return $this->normalizeAssetUrl(url($value, [], $this->shouldUseHttpsForAssets()));
            }

            return $this->normalizeAssetUrl(asset('storage/' . ltrim($value, '/'), $this->shouldUseHttpsForAssets()));
        }

        return null;
    }

    private function normalizeAssetUrl(?string $url): ?string
    {
        $url = app(\App\Services\Newsletter\NewsletterBanner::class)->availableUrl($url);
        if (! $url) {
            return null;
        }

        if (str_starts_with($url, '//')) {
            return ($this->shouldUseHttpsForAssets() ? 'https:' : 'http:') . $url;
        }

        if ($this->shouldUseHttpsForAssets() && str_starts_with($url, 'http://')) {
            return 'https://' . substr($url, 7);
        }

        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            return url($url, [], $this->shouldUseHttpsForAssets());
        }

        return $url;
    }

    private function shouldUseHttpsForAssets(): bool
    {
        if (app()->bound('request')) {
            try {
                return request()->isSecure();
            } catch (\Throwable) {
                // Fall through to config-based detection when there is no active request.
            }
        }

        $assetRoot = config('app.asset_url') ?: config('app.url');

        return parse_url((string) $assetRoot, PHP_URL_SCHEME) === 'https';
    }
}
