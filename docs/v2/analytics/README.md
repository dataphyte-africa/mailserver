# Analytics: current state and remaining work

The December 2026 scoped reader has local MySQL coverage against operational fixtures and the campaign detail response. Production provider reconciliation remains open.

## Available today

| Surface | Current source | What it provides |
| --- | --- | --- |
| Newsletter CP overview | `AnalyticsController::index` | Period-filtered campaign totals, delivery/open/click rates, daily send volume, and recent campaigns; super admins also see webhook health |
| Campaign detail and exports | `AnalyticsController::campaign` and export actions | Recipient status breakdown, open timing, top links, failures, summary CSV, and a queued provider stats sync with progress/status endpoint |
| Dashboard widget | `NewsletterWidget` | Recent newsletter volume and delivery/engagement summary from operational tables |
| Audience growth | `AudienceGrowthService` | Per-group or organisation unique joined total, current eligible membership total, and 12 monthly new/total-joined points; current excludes opt-outs and non-active subscribers |
| Ratings | `GroupEngagementService` and Engagement Ratings CP | Per-audience seven-bucket breakdown, manual organisation job, and scheduled recalculation |
| Form submissions | `ProductFormSubmissionController` and form services | Scoped submission lists and CSV export; application status transitions are separate from subscriptions |
| Delivery evidence | `CampaignSend`, `CampaignLinkClick`, `WebhookLog`, provider sync jobs | Operational send/event records that current reports query directly |

The CP analytics overview is **collection-filtered**, not a complete product-attributed reporting API. The monthly audience-growth series is a *join* series; `current` is a separate present-time eligible count, not a historical monthly net total. A person in multiple groups is deduplicated for organisation totals. Do not rename joined totals as net growth or infer historical unsubscribe-adjusted balances from this series.

## Scoped database reader

Resolve `AnalyticsReaderInterface` through the container. Its two supported reads accept the authenticated operator, an organisation ID, and an optional product ID. Super admins can select active organisations. Other operators need the active CP organisation context and its existing delegation. A product selection must be visible, active, and owned by that organisation. Both methods reject a foreign selection. Historical rows lacking consistent product, organisation and collection ownership are excluded. Team-only grants have no separate reporting entry point.

### Campaign performance

`campaignPerformance($operator, $organisationId, $productId, $from, $until)` takes optional immutable instants. The lower bound is inclusive and the upper bound exclusive. Bounds are converted to the application's configured timezone (default Africa/Lagos) for comparison with the stored campaign send time, using the same database-session clock convention as the CP. Campaigns with status sending, partial or sent and a recorded send time qualify, including campaigns with zero recipient rows. A campaign targeting a private audience is attributed to the sending product.

| Reader metric | Operational definition |
| --- | --- |
| campaigns | Distinct qualifying campaign IDs |
| recipient_rows | All matching campaign-send rows. The unique key is campaign plus subscriber, so a subscriber receiving two campaigns counts twice. Queued and skipped rows count here. |
| queued, skipped, sent_status, bounced, failed, complained | Each counts its exact current send status. |
| delivered | Current send status is delivered, opened or clicked. Together with the six exact-status counters above, this partitions recipient_rows. |
| opened, clicked | Rows with a non-null corresponding timestamp. Repeated events on one row count once. A later bounce or complaint can retain evidence of earlier engagement. |
| delivery_rate, open_rate, click_to_open_rate | Respectively delivered / recipient_rows, opened / delivered, and clicked / opened, multiplied by 100 and rounded to one decimal. An empty denominator yields zero. Timestamp evidence can outlive the delivery status, so these ratios are not clamped. |

The CP overview's `sent` and detail/export's `total_sent` count recipient rows. Overview `bounced` combines bounced and failed. Detail/export `failed` combines failed, bounced and complained. CP `click_rate` means clicks per open. The widget and overview's daily volume select by **recipient send time**, which omits unsent queued/skipped rows and can move a late send into another period. The scoped reader selects by **campaign send time** and reflects the latest stored outcomes, including subsequent provider updates.

### Audience growth

`audienceGrowth($operator, $organisationId, $productId)` uses engagement membership records and the existing twelve-month calendar series. Product reads cover public groups of that product. Organisation reads additionally include private groups owned directly by the organisation. For each subscriber, the earliest recorded join across included groups determines the month. Archived groups contribute join history. Each month reports new unique joiners and cumulative unique joiners, including members who joined before the twelve-month window. The all-time joined count also includes people who subsequently left.

`current` counts a subscriber once if at least one included group is unarchived, their membership is active, their subscriber status is active, and they have no opt-out for the owning organisation. It is a current snapshot. Group join history depends on the retained engagement rows and recalculation freshness.

## Remaining work

1. **Reconcile live evidence.** Compare stored send states and timestamp evidence to provider samples, including late outcomes and repeated events.
2. **Decide projection ownership when required.** The writer remains an unused placeholder. These reads query the operational database directly and require no event store, rollup, migration or rebuild.
3. **Complete product- and organisation-level reporting.** Extend reporting to historical opt-outs, audience rating history where retained, and form conversion/workflow. The current CP overview continues to use its collection filter. Keep private-audience attribution explicit.
4. **Build reproducible reporting reads.** The conceptual daily rollups in the older analytics contract (`campaign_performance_daily`, `subscriber_lifecycle_summary`, `audience_membership_summary`, `submission_workflow_summary`, `product_analytics_daily`) are not implemented as reporting tables. Decide whether direct indexed queries suffice at current volume, or introduce rollups with backfill, idempotent projection, replay/rebuild, and parity checks. Do not create tables only to match proposed names.
5. **Close form-funnel measurement.** Submission lists and exports exist, but hosted-page views, starts, successful submissions, consent selections, and conversion denominators are not one consolidated analytics model. Application workflow summaries also need explicit mode-specific definitions; subscription intake has no review status.
6. **Add verification and operating signals.** Cover multi-organisation isolation, filters, boundary dates, duplicate webhooks, late provider events, recipient deduplication, unsubscribed/suppressed exclusions, and export/onscreen parity. Define freshness, sync lag, backlog, failed-job, and reconciliation indicators before using the reports for operational decisions.

## Priority and acceptance

| Priority | Next deliverable | Acceptance evidence |
| --- | --- | --- |
| P0 | Metric dictionary and SQL/query parity audit | Representative campaigns and audiences reconcile to raw records, including partial and skipped sends; date/timezone rules written down |
| P0 | Scoped product/organisation report contract | Super/admin/operator results cannot cross delegated organisation or product boundaries; focused authorization tests pass |
| P1 | Database analytics reader/writer decision and implementation | Public methods return tested results instead of throwing, or unused contracts are removed deliberately |
| P1 | Form and audience trend reporting | Join/current/opt-out measures remain distinct; conversion denominators are observable and tested |
| P2 | Rollups or alternative read optimization | Measured query need, backfill/rebuild procedure, and parity tests before switching CP reads |
| Deferred | GA4 or alternate analytics store | GA4 may supplement acquisition/funnel behavior, never replace database operational truth; ClickHouse is not a current production requirement |

## Code and prior contract

Implementation: `app/Http/Controllers/CP/Newsletter/AnalyticsController.php`, `app/Widgets/NewsletterWidget.php`, `app/Services/Newsletter/AudienceGrowthService.php`, `app/Services/Newsletter/GroupEngagementService.php`, `app/Support/Platform/Analytics/`, and `app/Contracts/Analytics/`. Existing coverage includes `tests/Feature/AnalyticsCampaignPaginationTest.php`, `AudienceGrowthTest.php`, `NewsletterEngagementRatingsTest.php`, and `tests/Unit/PlatformContractsTest.php`. Older analytics design notes are archived locally and are not proof that their proposed read models exist; their pending-to-active conversion metric is superseded for new signup by immediate activation.
