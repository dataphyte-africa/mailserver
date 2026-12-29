<?php

namespace Tests\Feature;

use App\Jobs\Newsletter\RecomputeOrganisationEngagementJob;
use App\Models\Organisation;
use App\Models\OrganisationEngagementSetting;
use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use App\Models\SubscriberGroupEngagement;
use App\Models\SubscriberSubGroup;
use App\Services\Newsletter\GroupEngagementService;
use App\Services\Newsletter\OrganisationEngagementRecalculation;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class OrganisationEngagementRecalculationTest extends TestCase
{
    private function organisation(string $slug): Organisation
    {
        return Organisation::create([
            'name' => $slug, 'slug' => $slug, 'status' => 'active',
            'primary_collection_handle' => 'insight_newsletters',
        ]);
    }

    private function lastJob(): RecomputeOrganisationEngagementJob
    {
        return Bus::dispatched(RecomputeOrganisationEngagementJob::class)->last();
    }

    public function test_pages_are_bounded_fenced_and_complete_only_after_all_groups(): void
    {
        Bus::fake();
        $org = $this->organisation('paged');
        $group = SubscriberGroup::factory()->create(['organisation_id' => $org->id]);
        $preference = SubscriberSubGroup::factory()->create(['subscriber_group_id' => $group->id]);
        $members = Subscriber::factory()->count(23)->create();
        $preference->allSubscribers()->attach($members->modelKeys(), ['subscribed_at' => now()]);
        $second = SubscriberGroup::factory()->create(['organisation_id' => $org->id]);
        $archived = SubscriberGroup::factory()->create(['organisation_id' => $org->id, 'archived_at' => now()]);
        $foreign = SubscriberGroup::factory()->create(['organisation_id' => $this->organisation('other')->id]);

        $runs = app(OrganisationEngagementRecalculation::class);
        $this->assertTrue($runs->request($org->id));
        $first = $this->lastJob();
        $setting = OrganisationEngagementSetting::where('organisation_id', $org->id)->firstOrFail();
        $late = Subscriber::factory()->create();
        $preference->allSubscribers()->attach($late, ['subscribed_at' => now()]);
        $this->assertFalse($runs->request($org->id));
        app()->call([$first, 'handle']);
        $this->assertSame(20, SubscriberGroupEngagement::where('subscriber_group_id', $group->id)->count());
        $this->assertSame('running', $setting->refresh()->last_status);
        $this->assertNull($setting->last_recalculated_at);
        $next = $this->lastJob();
        app()->call([$first, 'handle']);
        $first->failed(new RuntimeException('stale'));
        $this->assertSame($next->pageToken, $setting->refresh()->checkpoint['token']);

        $this->travel(2)->hours();
        $this->assertTrue($runs->request($org->id, onlyIfDue: true));
        $this->assertSame($next->pageToken, $this->lastJob()->pageToken);
        foreach (range(1, 3) as $step) {
            app()->call([$this->lastJob(), 'handle']);
        }

        $this->assertSame('complete', $setting->refresh()->last_status);
        $this->assertNotNull($setting->last_recalculated_at);
        $this->assertNull($setting->checkpoint);
        $this->assertFalse($runs->request($org->id, onlyIfDue: true));
        $this->assertSame(23, SubscriberGroupEngagement::where('subscriber_group_id', $group->id)->count());
        $this->assertFalse($late->groupEngagements()->exists());
        $this->assertSame(7, $second->subGroups()->where('purpose', 'engagement')->count());
        $this->assertSame(0, $archived->subGroups()->count());
        $this->assertSame(0, $foreign->subGroups()->count());
    }

    public function test_due_command_and_serialized_database_jobs_finish_an_empty_group_once(): void
    {
        config(['queue.default' => 'database']);
        $org = $this->organisation('scheduled');
        SubscriberGroup::factory()->create(['organisation_id' => $org->id]);
        $this->artisan('newsletter:dispatch-engagement-recalculations')->assertSuccessful();
        $this->artisan('newsletter:dispatch-engagement-recalculations')->assertSuccessful();
        $queue = Queue::connection();
        $this->assertSame(1, $queue->size());
        $queue->pop()->fire();
        $setting = OrganisationEngagementSetting::where('organisation_id', $org->id)->firstOrFail();
        $this->assertSame('running', $setting->last_status);
        $this->assertNull($setting->last_recalculated_at);
        $queue->pop()->fire();
        $this->assertSame('complete', $setting->refresh()->last_status);
        $this->assertNotNull($setting->last_recalculated_at);
        $this->artisan('newsletter:dispatch-engagement-recalculations')->assertSuccessful();
        $this->assertSame(0, $queue->size());
    }

    public function test_legacy_payload_starts_only_a_pending_legacy_request(): void
    {
        Bus::fake();
        $org = $this->organisation('legacy');
        $setting = OrganisationEngagementSetting::create(['organisation_id' => $org->id, 'last_status' => 'queued']);
        $legacy = new RecomputeOrganisationEngagementJob($org->id);
        app()->call([$legacy, 'handle']);
        app()->call([$legacy, 'handle']);
        Bus::assertDispatchedTimes(RecomputeOrganisationEngagementJob::class, 1);
        app()->call([$this->lastJob(), 'handle']);
        app()->call([$legacy, 'handle']);
        $this->assertSame('complete', $setting->refresh()->last_status);
        Bus::assertDispatchedTimes(RecomputeOrganisationEngagementJob::class, 1);
    }

    public function test_failed_page_rolls_back_and_exhaustion_preserves_previous_completion(): void
    {
        Bus::fake();
        $org = $this->organisation('retry');
        $group = SubscriberGroup::factory()->create(['organisation_id' => $org->id]);
        $previous = now()->subMonth()->startOfSecond();
        $setting = OrganisationEngagementSetting::create(['organisation_id' => $org->id, 'last_recalculated_at' => $previous]);
        $runs = app(OrganisationEngagementRecalculation::class);
        $runs->request($org->id);
        $job = $this->lastJob();
        $error = new RuntimeException('page failed');
        $broken = $this->mock(GroupEngagementService::class);
        $broken->shouldReceive('recalculatePage')->once()->andReturnUsing(function () use ($group, $error) {
            $group->subGroups()->create(['name' => 'Partial', 'slug' => 'partial']);
            throw $error;
        });
        try {
            $job->handle($runs, $broken);
            $this->fail('Expected the queue to receive the exception.');
        } catch (RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }
        $this->assertSame(0, $group->subGroups()->count());
        $this->assertSame($job->pageToken, $setting->refresh()->checkpoint['token']);
        $job->failed($error);
        $this->assertSame('failed', $setting->refresh()->last_status);
        $this->assertSame('page failed', $setting->last_error);
        $this->assertTrue($previous->equalTo($setting->last_recalculated_at));
        $this->assertTrue($runs->request($org->id));
        $job->failed($error);
        $this->assertSame('queued', $setting->refresh()->last_status);
        $this->assertNull($setting->last_error);
    }
}
