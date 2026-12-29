<?php

namespace Tests\Feature;

use App\Jobs\Newsletter\DispatchCampaignJob;
use App\Jobs\Newsletter\SendNewsletterEmailJob;
use App\Mail\NewsletterMailable;
use App\Models\Campaign;
use App\Models\CampaignSend;
use App\Models\Organisation;
use App\Services\Newsletter\AudienceResolver;
use App\Services\Newsletter\CampaignSenderAuthorization;
use App\Services\Newsletter\NewsletterProductSetup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Statamic\Facades\User;
use Statamic\Http\Middleware\CP\CountUsers;
use Tests\CreatesApplication;

class CampaignSenderAuthorizationTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        $this->withoutMiddleware(CountUsers::class);
        $this->actingAs(User::findByEmail('admin@mailserver.test'));
    }

    public function test_cp_validates_exact_organisation_identity_for_writes_manual_and_test_delivery(): void
    {
        $org = $this->insight();
        $product = app(NewsletterProductSetup::class)->create($org, 'Local review', 'Local reporting');
        $alias = 'approved@example.test';
        config(["newsletter.organisation_from_addresses.{$org->id}" => [$alias]]);
        $payload = ['collection' => $product->primary_collection_handle, 'product_id' => $product->id,
            'name' => 'Spring', 'subject' => 'Spring', 'action' => 'draft', 'send_to_all' => 1];
        $store = cp_route('newsletter.campaigns.store');
        $this->get(cp_route('newsletter.campaigns.create'))->assertOk()->assertSee($alias);
        $this->postJson($store, ['from_email' => 'other@example.test'] + $payload)->assertJsonValidationErrors('from_email');
        $this->post($store, ['from_email' => $alias] + $payload)->assertSessionHasNoErrors()->assertRedirect();
        $campaign = Campaign::sole();
        $this->post(cp_route('newsletter.campaigns.test-send', $campaign), ['email' => 'reader@example.test'])
            ->assertSessionHas('success');
        Mail::assertSent(NewsletterMailable::class, 1);

        $update = cp_route('newsletter.campaigns.update', $campaign);
        $this->putJson($update, ['from_email' => 'other@example.test'] + $payload)->assertJsonValidationErrors('from_email');
        $this->assertSame($alias, $campaign->fresh()->from_email);
        $this->get(cp_route('newsletter.campaigns.edit', $campaign))->assertOk()->assertSee($alias);
        $this->assertSame($alias, Mail::sent(NewsletterMailable::class)->sole()->envelope()->from->address);
        config(["newsletter.organisation_from_addresses.{$org->id}" => []]);
        $this->putJson($update, $payload)->assertJsonValidationErrors('from_email');
        $this->postJson(cp_route('newsletter.campaigns.test-send', $campaign), ['email' => 'reader@example.test'])
            ->assertJsonValidationErrors('from_email');
        $this->artisan('newsletter:test-send', ['--campaign' => $campaign->id, '--to' => 'reader@example.test'])->assertFailed();
        $this->postJson(cp_route('newsletter.campaigns.send', $campaign), ['send_confirmation' => 1])
            ->assertJsonValidationErrors('from_email');
        Mail::assertSent(NewsletterMailable::class, 1);
        Queue::assertNothingPushed();
        $this->assertSame('draft', $campaign->fresh()->status);
        $this->put($update, ['from_email' => null] + $payload)->assertSessionHasNoErrors();
        $this->assertNull($campaign->fresh()->from_email);
        $this->post(cp_route('newsletter.campaigns.send', $campaign), ['send_confirmation' => 1])->assertSessionHas('success');
        Queue::assertPushed(DispatchCampaignJob::class);
    }

    public function test_due_and_already_queued_campaigns_fail_without_rewriting_sender_or_delivery_history(): void
    {
        $org = $this->insight();
        $campaign = Campaign::factory()->insight()->due()->create(['organisation_id' => $org->id, 'from_email' => 'external@example.test']);
        $this->artisan('campaigns:dispatch-scheduled')->expectsOutputToContain(CampaignSenderAuthorization::MESSAGE)->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertSame('failed', $campaign->fresh()->status);
        $this->assertSame('external@example.test', $campaign->fresh()->from_email);
        $this->assertNull($campaign->fresh()->sent_at);

        $queued = Campaign::factory()->insight()->create(['organisation_id' => $org->id, 'status' => 'sending', 'from_email' => 'external@example.test']);
        (new DispatchCampaignJob($queued->id))->handle(app(AudienceResolver::class));
        $this->assertSame('failed', $queued->fresh()->status);
        $this->assertSame(0, $queued->sends()->count());

        $send = CampaignSend::factory()->for($queued)->create(['status' => 'queued']);
        $delivered = CampaignSend::factory()->for($queued)->delivered()->create();
        (new SendNewsletterEmailJob($send->id))->handle();
        (new SendNewsletterEmailJob($delivered->id))->handle();
        $this->assertSame('failed', $send->fresh()->status);
        $this->assertSame(CampaignSenderAuthorization::MESSAGE, $send->fresh()->bounce_reason);
        $this->assertSame('delivered', $delivered->fresh()->status);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_revocation_blocks_retries_and_preserves_the_original_failure(): void
    {
        $org = $this->insight();
        $campaign = Campaign::factory()->insight()->create(['organisation_id' => $org->id, 'status' => 'partial', 'from_email' => 'revoked@example.test']);
        $send = CampaignSend::factory()->for($campaign)->failed()->create(['bounce_reason' => '421 Daily limit exceeded']);
        $this->postJson(cp_route('newsletter.campaigns.retry-failed', $campaign))->assertJsonValidationErrors('from_email');
        (new \App\Jobs\Newsletter\ResumeFailedCampaignSendsJob($campaign->id))->handle(app(\App\Services\Newsletter\CampaignSendRetryService::class));
        $this->artisan('campaigns:send-queued', ['--campaign' => $campaign->id, '--retry-failed' => true])
            ->expectsOutputToContain(CampaignSenderAuthorization::MESSAGE)->assertSuccessful();
        $this->assertSame('partial', $campaign->fresh()->status);
        $this->assertSame('421 Daily limit exceeded', $send->fresh()->bounce_reason);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_collection_domain_or_another_organisations_configuration_cannot_grant_a_sender(): void
    {
        $org = $this->insight();
        $other = Organisation::create(['name' => 'Other', 'slug' => 'other', 'primary_collection_handle' => 'insight_newsletters',
            'default_mail_domain' => 'example.test', 'newsletter_domain_status' => 'verified']);
        $policy = app(CampaignSenderAuthorization::class);
        $campaign = Campaign::factory()->insight()->create(['organisation_id' => $other->id]);
        $this->assertFalse($policy->allows($campaign));
        $campaign->from_email = 'approved@example.test';
        config(["newsletter.organisation_from_addresses.{$org->id}" => [$campaign->from_email]]);
        $this->assertFalse($policy->allows($campaign));
        $campaign->organisation()->associate($org);
        $this->assertTrue($policy->allows($campaign));
        $campaign->organisation()->dissociate();
        $this->assertFalse($policy->allows($campaign));
    }

    private function insight(): Organisation
    {
        return Organisation::create(['name' => 'Insight', 'slug' => 'insight-newsletters', 'primary_collection_handle' => 'insight_newsletters']);
    }
}
