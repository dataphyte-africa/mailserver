<?php

namespace Tests\Feature;

use App\Contracts\Analytics\AnalyticsReaderInterface;
use App\Contracts\Authorization\StatamicUserIdentityBridgeInterface;
use App\Models\Campaign;
use App\Models\CampaignSend;
use App\Models\Organisation;
use App\Models\OrganisationUserScope;
use App\Models\Product;
use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use App\Services\Newsletter\OrganisationMailOptOut;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Statamic\Facades\User;
use Statamic\Http\Middleware\CP\CountUsers;
use Tests\TestCase;

class ScopedAnalyticsReaderTest extends TestCase
{
    private function product(string $slug, ?Organisation $org = null): Product
    {
        $org ??= Organisation::create(['name' => $slug, 'slug' => $slug, 'status' => 'active']);
        return Product::create([
            'organisation_id' => $org->id, 'name' => $slug, 'slug' => $slug,
            'primary_collection_handle' => 'insight_newsletters', 'product_type' => 'newsletter', 'status' => 'active',
        ]);
    }

    public function test_campaign_totals_reconcile_to_raw_rows_and_campaign_detail(): void
    {
        $reader = app(AnalyticsReaderInterface::class);
        $actor = User::findByEmail('admin@mailserver.test');
        $product = $this->product('scoped');
        $other = $this->product('other');
        $sibling = $this->product('sibling', $product->organisation);
        $from = CarbonImmutable::parse('2026-11-30 23:00:00', 'UTC');
        $until = $from->addDay();
        $attributes = [
            'organisation_id' => $product->organisation_id, 'product_id' => $product->id,
            'collection' => 'insight_newsletters', 'sent_at' => $from->setTimezone(config('app.timezone')),
            'status' => 'partial', 'audience_scope' => 'organisation_private',
        ];
        $campaign = Campaign::factory()->create($attributes);
        foreach (['queued', 'sent', 'delivered', 'opened', 'clicked', 'failed', 'skipped', 'bounced', 'complained'] as $status) {
            CampaignSend::factory()->create([
                'campaign_id' => $campaign->id, 'status' => $status,
                'sent_at' => in_array($status, ['queued', 'skipped']) ? null : $until->addDay(),
                'opened_at' => in_array($status, ['opened', 'clicked', 'complained']) ? $until->addDays(2) : null,
                'clicked_at' => $status === 'clicked' ? $until->addDays(2) : null,
            ]);
        }

        $this->travelTo($until);
        $this->withoutMiddleware(CountUsers::class);
        $this->actingAs($actor, config('statamic.users.guards.cp', 'web'));
        $overview = $this->get(cp_route('newsletter.analytics.index', ['collection' => 'insight_newsletters', 'days' => 7]))
            ->assertOk()->viewData('totals');

        foreach ([
            [], // Qualifying campaign with zero recipients.
            ['sent_at' => $until->setTimezone(config('app.timezone'))],
            ['sent_at' => null], ['status' => 'draft'], ['collection' => 'wrong'],
            ['organisation_id' => $other->organisation_id], ['product_id' => $other->id],
            ['product_id' => $sibling->id], ['product_id' => null, 'organisation_id' => null],
        ] as $override) {
            Campaign::factory()->create(array_replace($attributes, $override));
        }

        $stats = $reader->campaignPerformance($actor, $product->organisation_id, $product->id, $from, $until);
        $this->assertSame([
            'campaigns' => 2, 'recipient_rows' => 9, 'queued' => 1, 'skipped' => 1,
            'sent_status' => 1, 'delivered' => 3, 'opened' => 3, 'clicked' => 1,
            'bounced' => 1, 'failed' => 1, 'complained' => 1,
            'delivery_rate' => 33.3, 'open_rate' => 100.0, 'click_to_open_rate' => 33.3,
        ], $stats);
        $this->assertSame(3, $reader->campaignPerformance($actor, $product->organisation_id, null, $from, $until)['campaigns']);

        $this->assertEquals($stats['recipient_rows'], $overview['sent']);
        $this->assertEquals($stats['bounced'] + $stats['failed'], $overview['bounced']);
        $this->assertEquals($stats['delivery_rate'], $overview['delivery_rate']);
        $this->assertEquals($stats['open_rate'], $overview['open_rate']);
        $this->assertEquals($stats['click_to_open_rate'], $overview['click_rate']);

        $detail = $this->getJson(cp_route('newsletter.analytics.campaign.status', $campaign))->assertOk()->json('metrics');
        $this->assertSame($stats['recipient_rows'], $detail['total_sent']);
        foreach (['opened', 'clicked', 'delivered', 'bounced', 'complained'] as $metric) {
            $this->assertSame($stats[$metric], $detail[$metric]);
        }
        $this->assertSame($stats['failed'] + $stats['bounced'] + $stats['complained'], $detail['failed']);
    }

    public function test_report_and_csv_share_campaign_boundaries_and_independent_growth_periods(): void
    {
        $actor = User::findByEmail('admin@mailserver.test');
        $product = $this->product('report');
        $sibling = $this->product('sibling', $product->organisation);
        $this->freezeTime();
        $this->withoutMiddleware(CountUsers::class);
        $this->actingAs($actor, config('statamic.users.guards.cp', 'web'));
        $day = '2025-01-31';
        foreach ([
            [$product, '2025-01-31 00:00:00'], [$product, '2025-01-31 23:59:59'],
            [$product, '2025-02-01 00:00:00'], [$sibling, '2025-01-31 12:00:00'],
        ] as [$owner, $sentAt]) {
            $campaign = Campaign::factory()->sent()->create([
                'organisation_id' => $owner->organisation_id, 'product_id' => $owner->id,
                'collection' => $owner->primary_collection_handle, 'sent_at' => $sentAt,
            ]);
            CampaignSend::factory()->opened()->create(['campaign_id' => $campaign->id]);
        }
        $group = SubscriberGroup::factory()->create([
            'organisation_id' => $product->organisation_id, 'product_id' => $product->id,
            'collection_handle' => $product->primary_collection_handle, 'audience_scope' => 'product_public',
        ]);
        Subscriber::factory()->create(['status' => 'active'])->groupEngagements()->create([
            'subscriber_group_id' => $group->id, 'first_joined_at' => now(), 'is_member' => true,
        ]);

        foreach (['product:'.$product->id => 2, 'organisation:'.$product->organisation_id => 3] as $selection => $count) {
            $filters = ['scope' => $selection, 'from' => $day, 'to' => $day];
            $page = $this->get(cp_route('newsletter.analytics.performance', $filters))->assertOk();
            $page->assertSee('Export report CSV')->assertSee($day.' through '.$day)
                ->assertSee('<th scope="row">Campaigns</th><td>'.$count.'</td>', false)
                ->assertSee('<dt>Currently eligible</dt><dd>1</dd>', false);
            $url = cp_route('newsletter.analytics.performance', $filters + ['format' => 'csv']);
            $page->assertSee($url);
            $csv = $this->get($url)->assertOk()->streamedContent();
            $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($csv)));
            array_shift($lines);
            $expected = [];
            foreach ($page->viewData('labels') as $key => $label) {
                $expected[] = ['Campaign', $label, "$day through $day", (string) $page->viewData('campaign')[$key]];
            }
            $growth = $page->viewData('growth');
            $this->assertSame(1, $growth['months'][11]['new']);
            $expected[] = ['Audience', 'Ever joined', now()->toDateString(), '1'];
            $expected[] = ['Audience', 'Currently eligible', now()->toDateString(), '1'];
            foreach ($growth['months'] as $month) {
                $expected[] = ['Audience', 'New joiners', $month['label'], (string) $month['new']];
                $expected[] = ['Audience', 'Cumulative joined', $month['label'], (string) $month['total_joined']];
            }
            $this->assertSame($expected, array_map(fn ($row) => array_slice($row, 3), $lines));
            $headers = [(string) $product->organisation_id, str_starts_with($selection, 'product:') ? (string) $product->id : '', config('app.timezone')];
            $this->assertSame([$headers], array_values(array_unique(array_map(fn ($row) => array_slice($row, 0, 3), $lines), SORT_REGULAR)));
        }
    }

    public function test_cp_report_and_csv_deny_foreign_scopes_and_validate_campaign_dates(): void
    {
        $own = $this->product('report-own');
        $foreign = $this->product('report-foreign');
        $actor = User::make()->id((string) Str::uuid())->email('operator-report@example.test');
        $actor->assignRole('scoped_operator');
        $actor->save();
        try {
            $identity = app(StatamicUserIdentityBridgeInterface::class)->provision($actor);
            OrganisationUserScope::create(['user_id' => $identity->id, 'organisation_id' => $own->organisation_id,
                'scope_role' => 'organisation_operator', 'status' => 'active']);
            $this->withoutMiddleware(CountUsers::class);
            $this->actingAs($actor, config('statamic.users.guards.cp', 'web'));
            $this->get(cp_route('newsletter.analytics.index'))->assertOk()->assertSee('Organisation and product report');
            $this->get(cp_route('newsletter.analytics.performance'))->assertOk()->assertSee($own->name)->assertDontSee($foreign->name);
            foreach (['organisation:'.$foreign->organisation_id, 'product:'.$foreign->id] as $scope) {
                foreach ([[], ['format' => 'csv']] as $format) {
                    $this->get(cp_route('newsletter.analytics.performance', ['scope' => $scope] + $format))->assertForbidden();
                }
            }
            $this->getJson(cp_route('newsletter.analytics.performance', ['from' => '2026-05-02', 'to' => '2026-05-01']))
                ->assertUnprocessable()->assertJsonValidationErrors('to');
        } finally {
            $actor->delete();
        }
    }

    public function test_growth_deduplicates_people_and_scopes_private_memberships_and_opt_outs(): void
    {
        $reader = app(AnalyticsReaderInterface::class);
        $actor = User::findByEmail('admin@mailserver.test');
        $product = $this->product('public');
        $foreign = $this->product('foreign');
        $attributes = ['organisation_id' => $product->organisation_id, 'product_id' => $product->id,
            'audience_scope' => 'product_public', 'collection_handle' => $product->primary_collection_handle];
        $public = SubscriberGroup::factory()->create($attributes);
        $private = SubscriberGroup::factory()->create(array_replace($attributes, ['product_id' => null, 'audience_scope' => 'organisation_private']));
        $archived = SubscriberGroup::factory()->create(array_replace($attributes, ['archived_at' => now()]));
        $mismatch = SubscriberGroup::factory()->create(array_replace($attributes, ['product_id' => $foreign->id]));
        $subscribers = Subscriber::factory()->count(7)->create(['status' => 'active']);
        $subscribers[6]->update(['status' => 'bounced']);
        foreach ([[$public, 0], [$private, 0], [$private, 1], [$public, 2], [$archived, 3], [$mismatch, 4], [$public, 5], [$public, 6]] as [$group, $index]) {
            $subscribers[$index]->groupEngagements()->create(['subscriber_group_id' => $group->id,
                'first_joined_at' => now()->startOfMonth(), 'is_member' => $index !== 5]);
        }
        app(OrganisationMailOptOut::class)->set($product->organisation_id, $subscribers[2]->id, true);
        $whole = $reader->audienceGrowth($actor, $product->organisation_id);
        $publicOnly = $reader->audienceGrowth($actor, $product->organisation_id, $product->id);
        $this->assertSame([6, 2, 6], [$whole['joined'], $whole['current'], $whole['months'][11]['new']]);
        $this->assertSame([5, 1, 5], [$publicOnly['joined'], $publicOnly['current'], $publicOnly['months'][11]['new']]);
    }

    public function test_operator_reads_own_scope_and_both_methods_reject_foreign_organisation_or_product(): void
    {
        $own = $this->product('own');
        $other = $this->product('elsewhere');
        $reader = app(AnalyticsReaderInterface::class);
        $operator = User::make()->id((string) Str::uuid())->email('scoped-report@example.test');
        $identity = app(StatamicUserIdentityBridgeInterface::class)->provision($operator);
        OrganisationUserScope::create(['user_id' => $identity->id, 'organisation_id' => $own->organisation_id,
            'scope_role' => 'organisation_operator', 'status' => 'active']);
        $this->assertSame(0, $reader->campaignPerformance($operator, $own->organisation_id, $own->id)['campaigns']);
        $this->assertSame(0, $reader->audienceGrowth($operator, $own->organisation_id)['current']);
        foreach (['campaignPerformance', 'audienceGrowth'] as $method) {
            foreach ([[$other->organisation_id, null], [$own->organisation_id, $other->id]] as [$org, $product]) {
                $this->assertThrows(fn () => $reader->{$method}($operator, $org, $product), AuthorizationException::class);
            }
        }
    }
}
