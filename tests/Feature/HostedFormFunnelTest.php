<?php

namespace Tests\Feature;

use App\Contracts\Authorization\StatamicUserIdentityBridgeInterface;
use App\Models\HostedFormVisit;
use App\Models\Organisation;
use App\Models\OrganisationUserScope;
use App\Models\Product;
use App\Models\ProductForm;
use App\Services\Forms\HostedFormFunnel;
use App\Services\Forms\ProductFormService;
use Illuminate\Support\Str;
use Statamic\Facades\User;
use Statamic\Http\Middleware\CP\CountUsers;
use Tests\TestCase;

class HostedFormFunnelTest extends TestCase
{
    private function form(string $slug, string $template = 'application_basic'): ProductForm
    {
        $org = Organisation::create(['name' => $slug, 'slug' => $slug, 'status' => 'active']);
        $product = Product::create(['organisation_id' => $org->id, 'name' => $slug, 'slug' => $slug,
            'status' => 'active', 'product_type' => 'newsletter', 'primary_collection_handle' => 'insight_newsletters']);

        return app(ProductFormService::class)->create($product, [
            'slug' => $slug, 'name' => $slug, 'template_family' => $template, 'field_definitions' => [
                ['handle' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                ['handle' => 'consent', 'label' => 'Consent', 'type' => 'checkbox', 'required' => false],
            ],
        ]);
    }

    private function visit(ProductForm $form): string
    {
        $page = $this->get('/forms/'.$form->slug)->assertOk()->assertSee('name="_hosted_visit"', false);
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));

        return $page->viewData('visitToken');
    }

    public function test_funnel_deduplicates_starts_and_conversions_and_uses_validated_consent(): void
    {
        $form = $this->form('survey');
        $token = ['_hosted_visit' => $this->visit($form)];
        $other = $this->form('other');
        $this->post('/forms/other/start', $token)->assertNoContent();
        $this->assertSame(0, app(HostedFormFunnel::class)->lastThirtyDays($form)['starts']);
        $this->post('/forms/survey/start', $token)->assertNoContent();
        $this->post('/forms/survey/start', $token)->assertNoContent();
        $this->postJson('/forms/survey/submit', $token)->assertUnprocessable();
        $this->postJson('/forms/other/submit', $token + ['email' => 'foreign@example.test'])->assertCreated();
        $this->assertSame(0, app(HostedFormFunnel::class)->lastThirtyDays($other)['submissions']);

        $this->postJson('/forms/survey/submit', $token + ['email' => 'yes@example.test', 'consent' => '1'])->assertCreated();
        $this->postJson('/forms/survey/submit', $token + ['email' => 'replay@example.test'])->assertCreated();
        $this->postJson('/forms/survey/submit', ['email' => 'embed@example.test'])->assertCreated();
        $this->postJson('/forms/survey/submit', ['_hosted_visit' => $this->visit($form), 'email' => 'no@example.test'])->assertCreated();
        $this->visit($form);

        $this->withoutMiddleware(CountUsers::class);
        $this->actingAs(User::findByEmail('admin@mailserver.test'), config('statamic.users.guards.cp', 'web'));
        $this->get(cp_route('product-forms.submissions.index', $form))->assertOk()->assertViewHas('funnel', [
            'views' => 3, 'starts' => 2, 'submissions' => 2, 'consent_offered' => 2, 'consent_selected' => 1,
        ])->assertSee('66.7%');
    }

    public function test_time_limits_pruning_and_untracked_surfaces(): void
    {
        $form = $this->form('window');
        $this->get('/forms/window/schema')->assertOk();
        $this->head('/forms/window')->assertOk();
        $this->assertDatabaseCount('hosted_form_visits', 0);
        $token = $this->visit($form);
        $this->travel(25)->hours();
        $this->postJson('/forms/window/submit', ['email' => 'late@example.test', '_hosted_visit' => $token])->assertCreated();
        $this->assertSame(0, app(HostedFormFunnel::class)->lastThirtyDays($form)['submissions']);

        $form->update(['settings' => ['accepting_submissions' => false]]);
        $this->get('/forms/window')->assertOk()->assertDontSee('_hosted_visit');
        $this->assertDatabaseCount('hosted_form_visits', 1);
        $this->travel(31)->days();
        $this->assertSame(0, app(HostedFormFunnel::class)->lastThirtyDays($form)['views']);
        $this->travel(60)->days();
        $this->artisan('model:prune', ['--model' => [HostedFormVisit::class]])->assertSuccessful();
        $this->assertDatabaseCount('hosted_form_visits', 0);
    }

    public function test_subscription_workspace_restricts_funnel_to_authorised_form_and_current_owner(): void
    {
        $own = $this->form('own', 'subscription_basic');
        $foreign = $this->form('foreign', 'subscription_basic');
        $this->visit($foreign);
        $this->visit($own);
        $actor = User::make()->id((string) Str::uuid())->email('analytics-operator@example.test');
        $actor->assignRole('scoped_operator');
        $actor->save();
        try {
            $identity = app(StatamicUserIdentityBridgeInterface::class)->provision($actor);
            OrganisationUserScope::create(['user_id' => $identity->id, 'organisation_id' => $own->organisation_id,
                'scope_role' => 'organisation_operator', 'status' => 'active']);
            $this->withoutMiddleware(CountUsers::class);
            $this->actingAs($actor, config('statamic.users.guards.cp', 'web'));
            $this->get(cp_route('subscription-forms.submissions.index', $own))->assertOk()
                ->assertViewHas('funnel', fn ($metrics) => $metrics['views'] === 1);
            $this->get(cp_route('subscription-forms.submissions.index', $foreign))->assertForbidden();
            $foreign->update(['organisation_id' => $own->organisation_id, 'product_id' => $own->product_id]);
            $this->get(cp_route('subscription-forms.submissions.index', $foreign))->assertOk()
                ->assertViewHas('funnel', fn ($metrics) => $metrics['views'] === 0);
        } finally {
            $actor->delete();
        }
    }
}
