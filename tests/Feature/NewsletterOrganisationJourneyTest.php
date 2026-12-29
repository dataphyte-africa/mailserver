<?php

namespace Tests\Feature;

use App\Jobs\Newsletter\DispatchCampaignJob;
use App\Jobs\Newsletter\ResumeFailedCampaignSendsJob;
use App\Jobs\Newsletter\SendNewsletterEmailJob;
use App\Mail\NewsletterMailable;
use App\Mail\SubscriptionManagementLinkMail;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\Campaign;
use App\Models\EntryModel;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\ProductForm;
use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use App\Services\Forms\ProductFormService;
use App\Services\Newsletter\AudienceResolver;
use App\Services\Newsletter\CampaignFinalizer;
use App\Services\Newsletter\CampaignSendRetryService;
use App\Services\Newsletter\NewsletterProductSetup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Blueprint;
use Statamic\Facades\User;
use Symfony\Component\Yaml\Yaml;
use Statamic\Http\Middleware\CP\CountUsers;
use Tests\CreatesApplication;

class NewsletterOrganisationJourneyTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    public static function publishers(): array
    {
        return [
            'Insight' => ['Insight Newsletters', 'insight_newsletters'],
            'Foundation' => ['Foundation Newsletters', 'foundation_newsletters'],
            'Academy' => ['Academy Newsletters', 'academy_newsletters'],
            'Policy Point' => ['Policy Point Newsletters', 'policy_point_newsletters'],
            'New publisher' => ['Local Publisher', null],
        ];
    }

    #[DataProvider('publishers')]
    public function test_publisher_journey(string $name, ?string $configuredCollection): void
    {
        $this->withoutMiddleware(CountUsers::class);
        $this->withoutVite();
        Mail::fake();
        Queue::fake();
        $website = 'https://publisher.example.test';
        config(['platform.organisation_team_enabled' => true, 'cors.allowed_origins' => [$website], 'newsletter.send_rate' => 60000]);
        $super = User::findByEmail('admin@mailserver.test');
        $this->actingAs($super);
        $create = cp_route('newsletter-setup.organisations.store');
        $this->get(cp_route('newsletter-setup.organisations.create'))->assertOk();
        $this->post($create, ['name' => $name])->assertSessionHasNoErrors()->assertRedirect();
        $this->post($create, ['name' => $name])->assertSessionHasNoErrors()->assertRedirect();
        $org = Organisation::where('slug', Str::slug($name))->sole();
        if ($configuredCollection === null) {
            config(["newsletter.organisation_from_addresses.{$org->id}" => [config('newsletter.fallback.from_email')]]);
        }
        $this->assertSame($configuredCollection, $org->primary_collection_handle);

        $foreign = Organisation::create(['name' => 'Other publisher', 'slug' => 'other-publisher']);
        $foreignGroup = app(NewsletterProductSetup::class)->create($foreign, 'Other publication', 'News')->subscriberGroups()->sole();
        $operator = User::make()->id((string) Str::uuid())->email(Str::uuid().'@example.test')->assignRole('scoped_operator');
        $operator->save();
        $editor = User::make()->id((string) Str::uuid())->email(Str::uuid().'@example.test');
        $editor->save();
        try {
            $this->put(cp_route('operator-scopes.update', $operator->id()), [
                'organisation_ids' => [$org->id], 'admin_organisation_ids' => [$org->id],
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->actingAs($operator);
            $this->post($create, ['name' => 'Forbidden'])->assertForbidden();
            $this->get(cp_route('newsletter-setup.show', $foreign))->assertForbidden();
            $setup = cp_route('newsletter-setup.store', $org);
            $publication = ['name' => 'Regional Policy and Markets Review', 'description' => 'Local reporting'];
            $this->post($setup, $publication)->assertSessionHasNoErrors()->assertRedirect();
            $this->post($setup, $publication)->assertSessionHasNoErrors()->assertRedirect();
            $product = $org->products()->sole();
            $group = $product->subscriberGroups()->sole();
            $choice = $group->subGroups()->sole()->id;
            $form = $this->publishSignupForm($org, $group->id, $website);
            $reader = $this->exerciseSubscriberLifecycle($org, $product, $form, $choice, $foreignGroup, $website);
            $token = $this->post(cp_route('org-team.invite', $org->id), [
                'role' => 'editor', 'product_id' => $product->id, 'email' => $editor->email(),
            ])->assertOk()->viewData('token');
            $this->actingAs($editor)->post(route('team.accept'), ['invitation_code' => $token])->assertRedirect();
            $entry = $this->writeIssue($product);
            $this->sendAndRetry($product, $entry, $reader, $configuredCollection, $super);
        } finally {
            $editor->delete();
            $operator->delete();
        }
    }

    public static function configuredIssues(): iterable
    {
        foreach (glob(__DIR__.'/../../resources/blueprints/collections/*/*.yaml') as $file) {
            $collection = basename(dirname($file));
            $blueprint = basename($file, '.yaml');
            yield "$collection/$blueprint" => [$collection, $blueprint];
        }
    }

    #[DataProvider('configuredIssues')]
    public function test_configured_product_editor_can_deliver_its_branded_issue(string $collection, string $handle): void
    {
        $this->withoutVite();
        $this->withoutMiddleware(CountUsers::class);
        Mail::fake();
        Queue::fake();
        Http::fake();
        config(['platform.organisation_team_enabled' => true, 'newsletter.send_rate' => 60000]);
        $org = Organisation::create(['slug' => config("newsletter.collections.{$collection}.organisation_slug"), 'name' => 'Publisher', 'primary_collection_handle' => $collection]);
        $product = app(NewsletterProductSetup::class)->create($org, 'Test publication', 'News');
        $definition = Yaml::parseFile(resource_path("blueprints/collections/$collection/$handle.yaml"));
        $blueprint = Blueprint::make($handle)->setNamespace("collections.$collection")->setContents($definition);
        $blueprint->save();
        $product->update(['blueprint_handle' => $handle, 'default_template_family' => $handle]);
        $expected = $blueprint->field('template')?->get('default') ?? 'emails.foundation.weekly';
        $group = $product->subscriberGroups()->sole();
        $reader = Subscriber::create(['email' => 'reader@example.test']);
        $reader->subGroups()->attach($group->subGroups()->sole()->id);

        $manager = User::make()->id((string) Str::uuid())->email(Str::uuid().'@example.test')->assignRole('scoped_operator');
        $editor = User::make()->id((string) Str::uuid())->email(Str::uuid().'@example.test');
        $manager->save();
        $editor->save();
        try {
            $this->actingAs(User::findByEmail('admin@mailserver.test'))->put(cp_route('operator-scopes.update', $manager->id()), [
                'organisation_ids' => [$org->id], 'admin_organisation_ids' => [$org->id],
            ])->assertSessionHasNoErrors()->assertRedirect();
            $token = $this->actingAs($manager)->post(cp_route('org-team.invite', $org->id), [
                'role' => 'editor', 'product_id' => $product->id, 'email' => $editor->email(),
            ])->assertOk()->viewData('token');
            $this->actingAs($editor)->post(route('team.accept'), ['invitation_code' => $token])->assertRedirect();
            $entry = $this->writeIssue($product);
            $this->assertSame($expected, $entry->fresh()->data['template'] ?? null);
            $this->assertEmpty($entry->fresh()->data['reply_to'] ?? null);
            $this->post(route('team.campaign.draft', $product), ['entry' => $entry->id, 'group' => $group->id,
                'name' => 'Test campaign', 'subject' => 'Spring reporting'])->assertSessionHasNoErrors()->assertRedirect();
            $campaign = $product->campaigns()->sole();
            $this->post(route('team.campaign.delivery', [$product, $campaign->id]), ['group' => $group->id,
                'action' => 'schedule', 'scheduled_at' => now()->addHour()->format('Y-m-d\TH:i'),
                'confirm' => 1])->assertSessionHasNoErrors()->assertRedirect();
            $this->artisan('campaigns:dispatch-scheduled')->assertSuccessful();
            Queue::assertNotPushed(DispatchCampaignJob::class);
            $this->travel(61)->minutes();
            $this->artisan('campaigns:dispatch-scheduled')->assertSuccessful();
            Queue::assertPushed(DispatchCampaignJob::class, fn ($job) => $job->campaignId === $campaign->id);
            (new DispatchCampaignJob($campaign->id))->handle(app(AudienceResolver::class));
            (new SendNewsletterEmailJob($campaign->sends()->sole()->id))->handle();
            $mail = Mail::sent(NewsletterMailable::class)->sole();
            $this->assertSame($expected, $mail->content()->view);
            $this->assertStringContainsString('Spring reporting.', $mail->render());
        } finally {
            $editor->delete();
            $manager->delete();
        }
    }

    private function publishSignupForm(Organisation $org, int $groupId, string $website): ProductForm
    {
        $this->post(cp_route('subscription-forms.store'), [
            'form_scope' => 'organisation', 'organisation_id' => $org->id,
            'public_preference_group_ids' => [$groupId], 'name' => 'Join our newsletters', 'slug' => 'signup',
            'template_family' => 'subscription_basic', 'status' => 'published', 'include_profession' => '1',
            'allowed_origins_text' => $website, 'success_message' => 'Thank you for joining.',
            'field_definitions_json' => json_encode([
                ['handle' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                ['handle' => 'consent', 'label' => 'I agree', 'type' => 'checkbox', 'required' => true],
            ]),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $form = ProductForm::where('organisation_id', $org->id)->sole();
        $this->assertEquals($form->id, $org->fresh()->primary_signup_form_id);
        return $form;
    }

    private function exerciseSubscriberLifecycle(Organisation $org, Product $product, ProductForm $form, int $choice, SubscriberGroup $foreignGroup, string $website): Subscriber
    {
        $foreignChoice = $foreignGroup->subGroups()->sole()->id;
        $forms = app(ProductFormService::class);
        $this->get($forms->hostedPageUrl($form))->assertOk()->assertSee($product->name);
        $schema = $this->getJson($forms->schemaUrl($form), ['Origin' => $website])->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', $website)->json();
        $this->assertEquals([$choice], collect($schema['preferences'])->pluck('sub_groups')->flatten(1)->pluck('id')->all());
        $endpoint = $schema['endpoint'];
        $origin = ['Origin' => $website];
        $this->options($endpoint, [], $origin + ['Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'Content-Type'])->assertHeader('Access-Control-Allow-Origin', $website);
        $payload = ['email' => 'reader@example.test', 'consent' => true, 'profession' => 'Reporter', 'preferences' => [$choice]];
        $this->postJson($endpoint, $payload, ['Origin' => 'https://other.example.test'])->assertForbidden();
        $this->postJson($endpoint, ['preferences' => [$foreignChoice]] + $payload, $origin)->assertUnprocessable();
        $this->assertDatabaseMissing('subscribers', ['email' => $payload['email']]);
        $this->postJson($endpoint, $payload, $origin)->assertCreated()->assertHeader('Access-Control-Allow-Origin', $website);
        $reader = Subscriber::whereEmail($payload['email'])->sole();
        $reader->subGroups()->attach($foreignChoice, ['subscribed_at' => now()]);
        $this->postJson($endpoint, ['email' => strtoupper($reader->email), 'profession' => 'Changed'] + $payload, $origin)
            ->assertOk()->assertJsonPath('status', 'management_link_sent');
        $this->assertSame('Reporter', $reader->fresh()->metadata['reader_profiles'][$org->id]['profession']);
        $link = Mail::queued(SubscriptionManagementLinkMail::class)->sole()->content()->with['preferencesUrl'];
        $action = $this->get($link)->assertOk()->assertSee($product->name)->assertDontSee($foreignGroup->name)->viewData('formUrl');
        $this->post($action, ['intent' => 'profile', 'first_name' => 'Ada'])->assertOk();
        $this->assertSame('Ada', $reader->fresh()->first_name);
        $confirm = $this->post($action, ['intent' => 'subscriptions'])->assertOk()->viewData('confirmUrl');
        $this->post($confirm, ['organisation_opt_out' => 1])->assertOk();
        $this->assertFalse($reader->subGroups()->whereKey($choice)->exists());
        $this->assertTrue($reader->subGroups()->whereKey($foreignChoice)->exists());
        $this->post($action, ['intent' => 'subscriptions', 'sub_groups' => [$choice]])->assertOk();
        $events = DB::table('newsletter_consent_events')->where('subscriber_id', $reader->id)->where('organisation_id', $org->id)
            ->orderBy('id')->pluck('action')->all();
        $this->assertSame(['signup', 'organisation_unsubscribe', 'resubscribe'], $events);
        $welcome = Mail::queued(SubscriptionConfirmationMail::class)->sole();
        $this->assertStringContainsString('Manage preferences', $welcome->render());
        $this->get($welcome->content()->with['preferencesUrl'])->assertOk()->assertSee($product->name);
        $this->post(route('product-forms.public.submit', $form->slug), ['email' => 'second@example.test'] + $payload)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get($forms->hostedPageUrl($form))->assertOk()->assertSee('role="dialog"', false);
        return $reader;
    }

    private function writeIssue(Product $product): EntryModel
    {
        $this->post(route('team.entry.create', $product), [
            'title' => 'Spring issue', 'body' => 'Spring reporting.',
            'template' => 'emails.layout', 'reply_to' => 'other@example.test',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $entry = EntryModel::where('collection', $product->primary_collection_handle)->where('blueprint', $product->blueprint_handle)->sole();
        $this->assertFalse($entry->published);
        $this->post(route('team.entry.publish', [$product, $entry->id]), ['confirm' => 1])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($entry->fresh()->published);
        return $entry;
    }

    private function sendAndRetry(Product $product, EntryModel $entry, Subscriber $reader, ?string $configuredCollection, $super): void
    {
        $collection = $product->primary_collection_handle;
        $group = $product->subscriberGroups()->sole();
        $this->post(route('team.campaign.draft', $product), [
            'entry' => $entry->id, 'group' => $group->id, 'name' => 'Spring send', 'subject' => 'Spring reporting',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $campaign = Campaign::where('product_id', $product->id)->sole();
        $this->post(route('team.campaign.delivery', [$product, $campaign->id]), [
            'group' => $group->id, 'action' => 'send', 'confirm' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        Queue::assertPushed(DispatchCampaignJob::class);
        (new DispatchCampaignJob($campaign->id))->handle(app(AudienceResolver::class));
        $sends = $campaign->sends()->orderBy('id')->get();
        $this->assertCount(2, $sends);
        (new SendNewsletterEmailJob($sends[0]->id))->handle();
        (new SendNewsletterEmailJob($sends[1]->id))->failed(new \RuntimeException('421 Daily limit exceeded'));
        $finalizer = app(CampaignFinalizer::class);
        $this->assertSame('partial', $finalizer->finalize($campaign->fresh()));
        $this->actingAs($super)->post(cp_route('newsletter.campaigns.retry-failed', $campaign))->assertRedirect();
        Queue::assertPushed(ResumeFailedCampaignSendsJob::class);
        (new ResumeFailedCampaignSendsJob($campaign->id))->handle(app(CampaignSendRetryService::class));
        $this->assertSame('sent', $sends[0]->fresh()->status);
        $this->assertSame('queued', $sends[1]->fresh()->status);
        foreach ($sends as $send) {
            (new SendNewsletterEmailJob($send->id))->handle();
        }
        $this->assertSame('sent', $finalizer->finalize($campaign->fresh()));
        Mail::assertSent(NewsletterMailable::class, 2);
        $mail = Mail::sent(NewsletterMailable::class, fn ($message) => $message->hasTo($reader->email))->sole();
        $this->assertSame('emails.standard-issue', $mail->content()->view);
        $this->assertStringContainsString('Spring reporting.', $mail->render());
        $this->assertSame($configuredCollection ? config("newsletter.collections.{$collection}.from_name") : $product->organisation->name, $mail->envelope()->from->name);
        if (! $configuredCollection) {
            $this->assertStringNotContainsString('href="https://dataphyte.org"', $mail->render());
        }
        $this->get(route('newsletter.archive.show', $campaign))->assertOk()->assertSee('Spring reporting.');
    }
}
