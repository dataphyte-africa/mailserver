<?php

namespace Tests\Feature;

use App\Contracts\Authorization\StatamicUserIdentityBridgeInterface;
use App\Models\Organisation;
use App\Models\OrganisationUserScope;
use App\Models\Product;
use App\Services\Platform\CpOperatorScope;
use App\Services\Platform\OrganisationTeam;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Statamic\Facades\User;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\CreatesApplication;

class OrganisationTeamTest extends TestCase
{
    use CreatesApplication;

    private $admin;
    private $recipient;
    private int $org;
    private int $product;
    private OrganisationTeam $team;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->withoutMiddleware(\Statamic\Http\Middleware\CP\CountUsers::class);
        config(['platform.organisation_team_enabled' => true]);
        $this->withoutVite();
        Mail::fake();
        foreach (glob(database_path('migrations/2024_03_07_*')) as $migration) {
            (require $migration)->up();
        }
        foreach (['create_subscribers_table', 'create_campaigns_table', 'create_subscriber_groups_table', 'create_sites_table', 'create_users_table', 'add_statamic_user_id_to_users_table', 'create_organisations_table',
            'create_products_table', 'create_organisation_user_scope_table', 'create_organisation_team_tables'] as $suffix) {
            (require glob(database_path("migrations/*_{$suffix}.php"))[0])->up();
        }
        $this->org = Organisation::create(['name' => 'A', 'slug' => 'a'])->id;
        $this->product = Product::create(['organisation_id' => $this->org, 'name' => 'Alpha', 'slug' => 'alpha', 'product_type' => 'newsletter'])->id;
        $this->admin = User::make()->id((string) Str::uuid())->email('ws1-'.Str::uuid().'@example.test')->assignRole('scoped_operator');
        $this->admin->save();
        $this->recipient = User::make()->id((string) Str::uuid())->email('recipient@example.test');
        $admin = app(StatamicUserIdentityBridgeInterface::class)->provision($this->admin);
        OrganisationUserScope::create(['user_id' => $admin->id, 'organisation_id' => $this->org,
            'scope_role' => 'organisation_admin', 'status' => 'active']);
        $this->team = app(OrganisationTeam::class);
    }

    protected function tearDown(): void
    {
        $this->admin?->delete();
        parent::tearDown();
    }

    private function invite(): string
    {
        return $this->team->invite($this->admin, $this->org, $this->product, 'Recipient@example.test', 'editor');
    }

    private function denied(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a denied request.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_invitation_requires_matching_identity_and_can_be_consumed_only_once(): void
    {
        $token = $this->invite();
        $this->assertDatabaseCount('team_product_grants', 0);
        $this->assertDatabaseHas('team_invitations', ['token_hash' => hash('sha256', $token)]);
        $this->actingAs($this->admin)->post(route('team.accept'), ['invitation_code' => $token])->assertForbidden();
        $this->actingAs($this->recipient)->post(route('team.accept'), ['invitation_code' => $token])->assertRedirect(route('team.workspace'));
        $this->get(route('team.workspace'))->assertOk()->assertSee('Alpha')->assertSee('editor');
        $this->post(route('team.accept'), ['invitation_code' => $token])->assertForbidden();
        $this->assertDatabaseCount('team_product_grants', 1);
        $this->assertDatabaseCount('team_access_events', 2);
        $this->assertStringNotContainsString($token, DB::table('team_access_events')->get()->toJson());
        $this->assertSame([], app(CpOperatorScope::class)->productIds($this->recipient));
        Mail::assertNothingOutgoing();
    }

    public function test_expired_revoked_reissued_and_demoted_inviter_codes_fail(): void
    {
        $old = $this->invite();
        $current = $this->invite();
        $this->denied(fn () => $this->team->accept($this->recipient, $old));
        $this->team->revoke($this->admin, $this->org, DB::table('team_invitations')->max('id'));
        $this->denied(fn () => $this->team->accept($this->recipient, $current));
        $expired = $this->invite();
        $this->travel(49)->hours();
        $this->denied(fn () => $this->team->accept($this->recipient, $expired));
        $current = $this->invite();
        OrganisationUserScope::query()->update(['status' => 'inactive']);
        $this->denied(fn () => $this->team->accept($this->recipient, $current));
        $this->assertDatabaseCount('team_product_grants', 0);
    }

    public function test_team_admin_is_confined_to_working_organisation_and_allowlisted_profiles(): void
    {
        $other = Organisation::create(['name' => 'B', 'slug' => 'b']);
        $foreign = Product::create(['organisation_id' => $other->id, 'name' => 'Beta', 'slug' => 'beta', 'product_type' => 'newsletter']);
        $this->actingAs($this->admin);
        $this->get(cp_route('org-team.index', $other->id))->assertForbidden();
        $this->get(cp_route('operator-scopes.index'))->assertForbidden();
        $this->get('/cp/users')->assertForbidden();
        $this->postJson(cp_route('user.exists'), ['email' => $this->recipient->email()])->assertForbidden();
        $input = ['email' => $this->recipient->email(), 'role' => 'editor', 'product_id' => $foreign->id];
        $this->post(cp_route('org-team.invite', $this->org), $input)->assertNotFound();
        $input['role'] = 'organisation_admin';
        $this->postJson(cp_route('org-team.invite', $this->org), $input)->assertUnprocessable();
        $this->assertDatabaseCount('team_invitations', 0);
    }

    public function test_disable_preserves_other_organisation_grants_and_revokes_local_pending_invite(): void
    {
        $this->team->accept($this->recipient, $this->invite());
        $member = DB::table('team_product_grants')->value('user_id');
        $other = Organisation::create(['name' => 'B', 'slug' => 'b']);
        $product = Product::create(['organisation_id' => $other->id, 'name' => 'Beta', 'slug' => 'beta', 'product_type' => 'newsletter']);
        DB::table('team_product_grants')->insert(['organisation_id' => $other->id, 'user_id' => $member,
            'product_id' => $product->id, 'role' => 'analyst', 'active' => true]);
        $pending = $this->invite();
        $this->actingAs($this->recipient)->get(route('team.workspace'))->assertSee('Alpha')->assertSee('Beta');
        $this->team->disable($this->admin, $this->org, $member);
        $this->get(route('team.workspace'))->assertDontSee('Alpha')->assertSee('Beta');
        $this->denied(fn () => $this->team->accept($this->recipient, $pending));
        $this->assertDatabaseHas('team_access_events', ['action' => 'disabled', 'organisation_id' => $this->org]);
    }
    public function test_guest_sign_in_returns_invitee_to_the_workspace(): void
    {
        $this->get(route('team.workspace'))->assertRedirect(route('login'));
        $this->assertSame(route('team.workspace'), session('url.intended'));
        $this->get('/')->assertOk()->assertSee('value="'.route('team.workspace').'"', false);
    }

    public function test_admin_can_issue_and_revoke_an_invitation_from_the_team_screen(): void
    {
        $this->actingAs($this->admin)->get(cp_route('org-team.index', $this->org))->assertOk()->assertSee('Invite to a product');
        $form = ['email' => $this->recipient->email(), 'product_id' => $this->product, 'role' => 'reviewer'];
        $this->post(cp_route('org-team.invite', $this->org), $form)->assertOk()->assertSee('Invitation code');
        $this->get(cp_route('org-team.index', $this->org))->assertSee($this->recipient->email());
        $id = DB::table('team_invitations')->value('id');
        $this->delete(cp_route('org-team.revoke', [$this->org, $id]))->assertRedirect(cp_route('org-team.index', $this->org));
        $this->assertDatabaseHas('team_invitations', ['id' => $id, 'status' => 'revoked']);
    }

    public function test_super_appointment_demotion_and_legacy_update_preserve_intended_roles(): void
    {
        $super = User::make()->id((string) Str::uuid())->email('super@example.test')->set('super', true);
        $url = cp_route('operator-scopes.update', $this->admin->id());
        $legacy = ['organisation_ids' => [$this->org]];
        $this->actingAs($super)->put($url, $legacy)->assertRedirect();
        $this->assertDatabaseHas('organisation_user_scope', ['scope_role' => 'organisation_admin']);
        $token = $this->invite();
        $this->put($url, $legacy + ['edit_admin_roles' => 1])->assertRedirect();
        $this->assertDatabaseHas('organisation_user_scope', ['scope_role' => 'organisation_operator']);
        $this->put($url, $legacy + ['admin_organisation_ids' => [$this->org]])->assertRedirect();
        $this->assertDatabaseHas('organisation_user_scope', ['scope_role' => 'organisation_admin']);
        $this->denied(fn () => $this->team->accept($this->recipient, $token));
        $this->actingAs($this->admin)->put($url, $legacy)->assertForbidden();
    }

    public function test_peer_self_and_super_accounts_cannot_accept_local_role_replacements(): void
    {
        $this->denied(fn () => $this->team->invite($this->admin, $this->org, $this->product, $this->admin->email(), 'editor'));
        $peer = app(StatamicUserIdentityBridgeInterface::class)->provision($this->recipient);
        OrganisationUserScope::create(['organisation_id' => $this->org, 'user_id' => $peer->id, 'status' => 'active', 'scope_role' => 'organisation_admin']);
        $code = $this->invite();
        $this->denied(fn () => $this->team->accept($this->recipient, $code));
        $super = User::make()->id((string) Str::uuid())->email('site-super@example.test')->set('super', true);
        $code = $this->team->invite($this->admin, $this->org, $this->product, $super->email(), 'editor');
        $this->denied(fn () => $this->team->accept($super, $code));
        $this->assertDatabaseCount('team_product_grants', 0);
        $this->assertDatabaseHas('organisation_user_scope', ['user_id' => $peer->id, 'scope_role' => 'organisation_admin', 'status' => 'active']);
    }

    public function test_failed_audit_rolls_back_new_identity_invitation_and_grant_together(): void
    {
        $token = $this->invite();
        DB::statement("CREATE TRIGGER reject_event BEFORE INSERT ON team_access_events BEGIN SELECT RAISE(ABORT, 'unavailable'); END");
        try {
            $this->team->accept($this->recipient, $token);
            $this->fail('Expected audit insertion failure.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('team_product_grants', 0);
        $this->assertDatabaseHas('team_invitations', ['status' => 'pending']);
        DB::statement('DROP TRIGGER reject_event');
        $this->team->accept($this->recipient, $token);
        $this->assertDatabaseCount('team_product_grants', 1);
    }

    public function test_disabled_cp_and_operator_replacement_work_on_the_pre_team_schema(): void
    {
        config(['platform.organisation_team_enabled' => false]);
        (require database_path('migrations/2026_12_29_140000_create_organisation_team_tables.php'))->down();
        $this->actingAs($this->admin)->get(cp_route('newsletter.organisation-context.index'))->assertOk();
        $this->get(cp_route('org-team.index', $this->org))->assertNotFound();
        $this->get(route('team.workspace'))->assertNotFound();

        $super = User::make()->id((string) Str::uuid())->email('super@example.test')->set('super', true);
        $this->actingAs($super)->get(cp_route('operator-scopes.index', ['user' => $this->admin->id()]))
            ->assertOk()->assertDontSee('name="admin_organisation_ids[]"', false)->assertDontSee('name="edit_admin_roles"', false);
        $other = Organisation::create(['name' => 'B', 'slug' => 'b']);
        $url = cp_route('operator-scopes.update', $this->admin->id());
        $this->put($url, ['organisation_ids' => [$this->org, $other->id], 'admin_organisation_ids' => 'ignored'])->assertRedirect();
        $this->assertDatabaseHas('organisation_user_scope', ['organisation_id' => $this->org, 'scope_role' => 'organisation_operator', 'status' => 'active']);
        $this->put($url, ['organisation_ids' => [$other->id]])->assertRedirect();
        $this->assertDatabaseHas('organisation_user_scope', ['organisation_id' => $this->org, 'status' => 'inactive']);
        $this->assertDatabaseHas('organisation_user_scope', ['organisation_id' => $other->id, 'scope_role' => 'organisation_operator', 'status' => 'active']);
    }

    public function test_bounded_staff_cannot_use_broad_cp_role_or_disabled_feature(): void
    {
        $this->recipient->assignRole('scoped_operator');
        $this->team->accept($this->recipient, $this->invite());
        $this->actingAs($this->recipient);
        foreach (['newsletter.entries.index', 'newsletter.campaigns.index', 'newsletter.subscribers.index', 'collections.index', 'product-forms.index', 'users.index', 'assets.index'] as $name) {
            $response = $this->getJson(cp_route($name));
            $this->assertSame(403, $response->status(), $name.' '.$response->headers->get('Location'));
        }
        $campaign = DB::table('campaigns')->insertGetId(['name' => 'Draft', 'subject' => 'Draft', 'from_name' => 'Test', 'from_email' => 'fixture@example.test']);
        $this->postJson(cp_route('newsletter.campaigns.send', $campaign))->assertForbidden();
        $this->postJson(cp_route('newsletter.campaigns.approve', $campaign))->assertForbidden();
        $this->assertDatabaseHas('campaigns', ['id' => $campaign, 'status' => 'draft']);
        Mail::assertNothingOutgoing();
        $this->get(cp_route('dashboard'))->assertRedirect(route('team.workspace'));
        config(['platform.organisation_team_enabled' => false]);
        $this->get(route('team.workspace'))->assertNotFound();
        $this->actingAs($this->admin)->get(cp_route('org-team.index', $this->org))->assertNotFound();
    }

}
