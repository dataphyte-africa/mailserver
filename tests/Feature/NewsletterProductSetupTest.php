<?php

namespace Tests\Feature;

use App\Contracts\Authorization\StatamicUserIdentityBridgeInterface;
use App\Models\Campaign;
use App\Models\EntryModel;
use App\Models\Organisation;
use App\Models\OrganisationUserScope;
use App\Models\Product;
use App\Models\ProductForm;
use App\Services\Forms\PrimarySignupForm;
use App\Services\Forms\ProductFormService;
use App\Services\Forms\ProductFormSubscriptionService;
use App\Services\Newsletter\NewsletterProductSetup;
use App\Services\Platform\StatamicNewsletterProductSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Str;
use Statamic\Facades\Blueprint;
use Statamic\Facades\User;
use Statamic\Http\Middleware\CP\CountUsers;
use Tests\CreatesApplication;

class NewsletterProductSetupTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    public function test_standard_products_keep_their_blueprints_audiences_forms_and_archives_after_retry_and_sync(): void
    {
        $org = Organisation::create(['name' => 'Insight', 'slug' => 'insight-newsletters', 'primary_collection_handle' => 'insight_newsletters']);
        $setup = app(NewsletterProductSetup::class);
        $first = $setup->create($org, 'Market Watch', 'Market reporting');
        $legacy = $this->form($org, 'Signup');
        $second = $setup->create($org, 'Budget Brief', 'Budget reporting');
        $this->assertTrue($setup->create($org, 'Budget Brief', 'Budget reporting')->is($second));
        app(StatamicNewsletterProductSyncService::class)->sync(false, 'insight_newsletters');
        $this->assertSame(2, Product::where('default_template_family', 'standard_issue')->count());
        $this->assertNotSame($first->blueprint_handle, $second->blueprint_handle);
        foreach ([$first, $second] as $product) {
            $blueprint = Blueprint::find("collections.insight_newsletters.{$product->blueprint_handle}");
            $this->assertSame($product->name, $blueprint->title());
            $this->assertSame('emails.standard-issue', $blueprint->field('template')->get('default'));
            $group = $product->subscriberGroups()->sole();
            $this->assertTrue($group->is_public_preference);
            $this->assertEquals($product->organisation_id, $group->organisation_id);
            $this->assertSame('preference', $group->subGroups()->sole()->purpose);
            $this->get(route('newsletter.archive.index', [$org, 'insight_newsletters', $product]))->assertOk()->assertSee($product->name);
        }
        $entry = EntryModel::create([
            'site' => 'default', 'collection' => 'insight_newsletters', 'blueprint' => $first->blueprint_handle,
            'slug' => 'may-issue', 'date' => '2026-05-01', 'published' => true,
            'data' => ['title' => 'May issue', 'content' => '<p>Weekly market figures</p>'],
        ]);
        $campaign = Campaign::create(['organisation_id' => $org->id, 'product_id' => $first->id, 'entry_id' => $entry->id,
            'collection' => 'insight_newsletters', 'name' => 'May issue', 'subject' => 'Market figures', 'status' => 'sent', 'sent_at' => now()]);
        $this->get(route('newsletter.archive.show', $campaign))->assertOk()->assertSee('Weekly market figures')->assertSee($first->name);
        $this->get(route('newsletter.archive.index', [$org, 'insight_newsletters', $second]))->assertDontSee('Market figures');
        $this->assertSame([$first->subscriberGroups()->sole()->id], app(ProductFormSubscriptionService::class)->approvedPreferences($legacy->fresh())->modelKeys());
    }

    public function test_first_publication_archiving_and_replacement_keep_other_hosted_forms_available(): void
    {
        $org = Organisation::create(['name' => 'Local', 'slug' => 'local']);
        $product = app(NewsletterProductSetup::class)->create($org, 'Daily', 'Daily news');
        $service = app(ProductFormService::class);
        $attributes = ['name' => 'Join', 'template_family' => 'subscription_basic', 'public_preference_group_ids' => [$product->subscriberGroups()->sole()->id],
            'field_definitions' => [['handle' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]]];
        $first = $service->createForOrganisation($org, $attributes);
        $second = $service->createForOrganisation($org, ['name' => 'Subscribe'] + $attributes);
        $this->assertEquals($first->id, $org->fresh()->primary_signup_form_id);
        app(PrimarySignupForm::class)->choose($org, $second->id);
        $this->assertEquals($second->id, $org->fresh()->primary_signup_form_id);
        $this->get($service->hostedPageUrl($first))->assertOk();
        $this->get($service->hostedPageUrl($second))->assertOk();
        $service->updateForOrganisation($second, $org, ['status' => 'archived', 'name' => 'Subscribe'] + $attributes);
        $this->assertEquals($first->id, $org->fresh()->primary_signup_form_id);
        $this->get($service->hostedPageUrl($second))->assertNotFound();
    }

    public function test_setup_and_primary_selection_require_admin_access_in_the_active_organisation(): void
    {
        $this->withoutMiddleware(CountUsers::class);
        $org = Organisation::create(['name' => 'Local', 'slug' => 'insight-newsletters', 'primary_collection_handle' => 'insight_newsletters']);
        $foreign = Organisation::create(['name' => 'Other', 'slug' => 'other']);
        $operator = User::make()->id((string) Str::uuid())->email(Str::uuid().'@example.test')->assignRole('scoped_operator');
        $operator->save();
        try {
            $user = app(StatamicUserIdentityBridgeInterface::class)->provision($operator);
            $scope = OrganisationUserScope::create(['user_id' => $user->id, 'organisation_id' => $org->id, 'scope_role' => 'organisation_operator', 'status' => 'active']);
            $this->actingAs($operator, config('statamic.users.guards.cp', 'web'));
            $url = cp_route('newsletter-setup.store', $org);
            $this->post($url)->assertForbidden();
            $scope->update(['scope_role' => 'organisation_admin']);
            $this->get(cp_route('dashboard'))->assertOk()->assertSee('Set up your first newsletter');
            $this->post(cp_route('newsletter-setup.store', $foreign))->assertForbidden();
            $this->post($url, ['name' => 'Local News', 'description' => 'Local stories'])->assertSessionHasNoErrors()->assertRedirect();
            $created = $org->products()->sole();
            $this->get(cp_route('collections.entries.create', [$created->primary_collection_handle, 'default', 'blueprint' => $created->blueprint_handle]))->assertOk();
            $first = $this->form($org, 'First');
            $this->get(cp_route('newsletter-setup.show', $org))->assertOk()->assertSee('First');
            $second = $this->form($org, 'Second');
            $this->get(cp_route('newsletter-setup.show', $org))->assertOk()->assertSee('Choose primary form');
            $choose = cp_route('newsletter-setup.primary-form', $org);
            $this->put($choose, ['form_id' => $this->form($foreign, 'Elsewhere')->id])->assertSessionHasErrors('form_id');
            $this->assertNull($org->fresh()->primary_signup_form_id);
            $this->put($choose, ['form_id' => $second->id])->assertSessionHasNoErrors();
            $this->assertEquals($second->id, $org->fresh()->primary_signup_form_id);
            $this->assertSame('published', $first->fresh()->status);
        } finally {
            $operator->delete();
        }
    }

    private function form(Organisation $org, string $name): ProductForm
    {
        return ProductForm::create(['organisation_id' => $org->id, 'form_scope' => 'organisation', 'name' => $name,
            'slug' => Str::slug($name), 'mode' => 'subscription', 'template_family' => 'subscription_basic',
            'status' => 'published', 'field_definitions' => []]);
    }
}
