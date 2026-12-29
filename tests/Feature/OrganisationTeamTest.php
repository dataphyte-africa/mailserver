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
            'create_products_table', 'create_organisation_user_scope_table', 'create_organisation_team_tables', 'bind_campaigns_to_editor_grants'] as $suffix) {
            (require glob(database_path("migrations/*_{$suffix}.php"))[0])->up();
        }
        $this->org = Organisation::create(['name' => 'A', 'slug' => 'a'])->id;
        config(["newsletter.organisation_from_addresses.{$this->org}" => [config('newsletter.fallback.from_email'), 'fixture@example.test']]);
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
        $this->get(route('team.workspace'))->assertOk()->assertSee('Alpha')->assertSee('Editor');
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
        $form = ['email' => $this->recipient->email(), 'product_id' => $this->product, 'role' => 'editor'];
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
        (require database_path('migrations/2026_12_29_200000_bind_campaigns_to_editor_grants.php'))->down();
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

    public function test_super_can_provision_a_roleless_sign_in_then_recipient_activates_and_accepts(): void
    {
        $email = 'onboarding-'.Str::uuid().'@example.test';
        $token = $this->team->invite($this->admin, $this->org, $this->product, $email, 'editor');
        $super = User::make()->id((string) Str::uuid())->email('super@example.test')->set('super', true);
        config(['statamic.editions.pro' => true]);
        $this->actingAs($this->admin)->postJson(cp_route('users.store'), ['email' => $email])->assertForbidden();
        $this->actingAs($super)->get(cp_route('operator-scopes.index'))->assertOk()->assertSee($email)->assertSee('Create sign-in');
        try {
            $response = $this->withSession(['statamic_elevated_session' => now()->timestamp])->postJson(cp_route('users.store'), [
                'email' => $email, 'invitation' => ['send' => false],
            ])->assertOk();
            $account = User::findByEmail($email);
            $this->assertFalse($account->isSuper());
            $this->assertFalse($account->hasPermission('access cp'));
            $this->assertDatabaseCount('team_product_grants', 0);
            $activation = basename(parse_url($response->json('activationUrl'), PHP_URL_PATH));
            auth()->logout();
            $password = Str::random(32);
            $this->post(route('statamic.account.activate.action'), [
                'email' => $email, 'password' => $password, 'password_confirmation' => $password,
                'token' => $activation, 'redirect' => route('team.workspace'),
            ])->assertRedirect(route('team.workspace'));
            $this->post(route('statamic.login'), ['email' => $email, 'password' => $password, '_redirect' => route('team.workspace')])
                ->assertRedirect(route('team.workspace'));
            $this->post(route('team.accept'), ['invitation_code' => $token])->assertRedirect(route('team.workspace'));
            $this->assertDatabaseHas('team_product_grants', ['product_id' => $this->product, 'role' => OrganisationTeam::EDITOR, 'active' => true]);
            Mail::assertNothingOutgoing();
        } finally {
            User::findByEmail($email)?->delete();
        }
    }

    public function test_product_banner_upload_uses_only_the_assigned_product_directory(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::fake('public');
        $other = Product::create(['organisation_id' => $this->org, 'name' => 'B', 'slug' => 'b', 'product_type' => 'newsletter']);
        $this->team->accept($this->recipient, $this->invite());
        $this->actingAs($this->recipient);
        $image = \Illuminate\Http\UploadedFile::fake()->image('banner.png', 16, 16);
        $this->postJson(route('team.assets.upload', $other), ['banner' => $image])->assertForbidden();
        $this->postJson(route('team.assets.upload', $this->product), ['banner' => $image, 'product_id' => $other->id])->assertOk();
        $files = $disk->allFiles();
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('product-branding/'.$this->product.'/newsletter-overrides/', $files[0]);
        DB::table('team_product_grants')->update(['role' => 'analyst']);
        $this->postJson(route('team.assets.upload', $this->product), ['banner' => $image])->assertForbidden();
        $this->assertCount(1, $disk->allFiles());
    }

    public function test_manager_can_remove_only_one_active_preference_in_the_assigned_audience(): void
    {
        foreach (['create_email_templates_table', 'create_subscriber_sub_groups_table', 'create_product_forms_table',
            'create_product_form_submissions_table', 'add_ownership_columns_to_product_owned_records', 'add_private_newsletter_audiences',
            'add_collection_handle_to_subscriber_groups_table', 'add_archive_columns_to_audience_structures',
            'create_subscriber_sub_group_pivot_table', 'record_private_audience_member_source', 'add_newsletter_engagement_segments',
            'create_campaign_audiences_table', 'create_campaign_sends_table', 'create_organisation_subscriber_opt_outs',
            'create_newsletter_consent_events'] as $suffix) {
            (require glob(database_path("migrations/*_{$suffix}.php"))[0])->up();
        }
        $product = Product::findOrFail($this->product);
        $product->update(['primary_collection_handle' => 'issues']);
        $foreignOrg = Organisation::create(['name' => 'Foreign', 'slug' => 'foreign']);
        $foreign = Product::create(['organisation_id' => $foreignOrg->id, 'name' => 'Foreign', 'slug' => 'foreign', 'product_type' => 'newsletter',
            'primary_collection_handle' => 'issues']);
        $group = fn ($owner, $slug) => DB::table('subscriber_groups')->insertGetId(['organisation_id' => $owner->organisation_id,
            'product_id' => $owner->id, 'name' => $slug, 'slug' => $slug, 'collection_handle' => 'issues']);
        $localGroup = $group($product, 'local');
        $foreignGroup = $group($foreign, 'foreign');
        $segment = fn ($owner, $slug) => DB::table('subscriber_sub_groups')->insertGetId([
            'subscriber_group_id' => $owner, 'name' => $slug, 'slug' => $slug,
        ]);
        $weekly = $segment($localGroup, 'weekly');
        $daily = $segment($localGroup, 'daily');
        $external = $segment($foreignGroup, 'external');
        $reader = fn ($email) => DB::table('subscribers')->insertGetId(['email' => $email]);
        $shared = $reader('shared@example.test');
        $foreignOnly = $reader('foreign-only@example.test');
        $optedOut = $reader('opted-out@example.test');
        $join = fn ($id, $segment) => DB::table('subscriber_sub_group')->insertGetId(['subscriber_id' => $id, 'subscriber_sub_group_id' => $segment]);
        $target = $join($shared, $weekly);
        $sibling = $join($shared, $daily);
        $other = $join($shared, $external);
        $join($foreignOnly, $external);
        $suppressed = $join($optedOut, $weekly);
        app(\App\Services\Newsletter\OrganisationMailOptOut::class)->set($this->org, $optedOut, true);
        $this->team->accept($this->recipient, $this->invite());
        $this->actingAs($this->recipient);
        $list = route('team.members.index', [$product, $localGroup]);
        $remove = fn ($id) => route('team.members.destroy', [$product, $localGroup, $id]);
        $this->get($list)->assertForbidden();
        $this->delete($remove($target))->assertForbidden();
        DB::table('team_product_grants')->update(['role' => 'manager']);
        $this->get($list)->assertOk()->assertSee('shared@example.test')->assertSee('weekly')->assertSee('daily')
            ->assertDontSee('foreign-only@example.test')->assertDontSee('opted-out@example.test');
        $this->get(route('team.members.index', [$product, $foreignGroup]))->assertNotFound();
        $this->get(route('team.members.index', [$foreign, $foreignGroup]))->assertForbidden();
        $this->delete($remove($other))->assertNotFound();
        $this->delete($remove($suppressed))->assertNotFound();
        $this->delete($remove($target), ['subscriber_id' => $foreignOnly, 'status' => 'unsubscribed'])->assertRedirect($list);
        $this->delete($remove($target))->assertNotFound();
        $this->assertDatabaseCount('newsletter_consent_events', 1);
        $event = DB::table('newsletter_consent_events')->sole();
        $this->assertSame('team_preference_removed', $event->action);
        $this->assertSame($this->recipient->id(), json_decode($event->choices, true)['operator_id']);
        $this->assertDatabaseHas('subscribers', ['id' => $shared, 'status' => 'active']);
        $this->assertDatabaseHas('subscriber_sub_group', ['id' => $sibling, 'unsubscribed_at' => null]);
        $this->assertDatabaseHas('subscriber_sub_group', ['id' => $other, 'unsubscribed_at' => null]);
        $this->assertDatabaseHas('subscriber_group_engagements', ['subscriber_id' => $shared, 'subscriber_group_id' => $localGroup, 'is_member' => true]);
        $this->assertDatabaseMissing('subscriber_group_engagements', ['subscriber_group_id' => $foreignGroup]);
        DB::statement("CREATE TRIGGER reject_consent BEFORE INSERT ON newsletter_consent_events BEGIN SELECT RAISE(ABORT, 'unavailable'); END");
        $this->delete($remove($sibling))->assertStatus(500);
        $this->assertDatabaseHas('subscriber_sub_group', ['id' => $sibling, 'unsubscribed_at' => null]);
        $this->assertDatabaseHas('subscriber_group_engagements', ['subscriber_id' => $shared, 'subscriber_group_id' => $localGroup, 'is_member' => true]);
        DB::statement('DROP TRIGGER reject_consent');
        $this->delete($remove($sibling))->assertRedirect($list);
        $this->assertDatabaseHas('subscriber_group_engagements', ['subscriber_id' => $shared, 'subscriber_group_id' => $localGroup, 'is_member' => false]);
        $this->get($list)->assertOk()->assertDontSee('shared@example.test');
        DB::table('subscriber_groups')->where('id', $localGroup)->update(['audience_scope' => 'organisation_private']);
        $this->get($list)->assertNotFound();
        DB::table('team_product_grants')->update(['active' => false]);
        $this->get($list)->assertForbidden();
        Mail::assertNothingOutgoing();
    }

    public function test_legacy_roles_and_pending_codes_cannot_gain_editor_delivery_or_manager_authority(): void
    {
        $code = $this->invite();
        DB::table('team_invitations')->update(['role' => 'editor']);
        $this->denied(fn () => $this->team->accept($this->recipient, $code));
        $this->assertDatabaseCount('team_product_grants', 0);
        $this->team->accept($this->recipient, $this->invite());
        $access = app(\App\Services\Platform\TeamProductAccess::class);
        $product = Product::findOrFail($this->product);
        foreach (['manager', 'editor', 'approver', 'sender', 'reviewer', 'analyst'] as $legacy) {
            DB::table('team_product_grants')->update(['role' => $legacy]);
            $grant = $access->assignment($this->recipient, $product);
            $this->assertSame($legacy, $grant->role);
            $this->assertFalse($access->allows($grant, 'campaigns.deliver'));
            $this->assertFalse($access->allows($grant, 'entries.publish'));
            $this->actingAs($this->recipient)->postJson(route('team.campaign.delivery', [$product, 1]))->assertForbidden();
            $this->postJson(route('team.entry.create', $product))->assertForbidden();
        }
        $this->actingAs($this->admin)->postJson(cp_route('org-team.invite', $this->org), [
            'role' => 'manager', 'email' => 'a@example.test', 'product_id' => $product->id,
        ])->assertUnprocessable();
        $manager = $access->assignment($this->admin, $product);
        $this->assertSame('organisation_admin', $manager->role);
        $this->assertTrue($access->allows($manager, 'audiences.manage_memberships'));
        $this->get(route('team.workspace'))->assertOk()->assertSee('Manage newsletter setup')->assertSee('Manager');
    }

    public function test_editor_publishes_and_authorizes_only_assigned_product_deliveries(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        foreach (['create_email_templates_table', 'create_subscriber_sub_groups_table', 'add_ownership_columns_to_product_owned_records',
            'add_private_newsletter_audiences', 'add_collection_handle_to_subscriber_groups_table', 'add_archive_columns_to_audience_structures',
            'make_campaign_sender_fields_nullable', 'create_campaign_audiences_table', 'create_campaign_sends_table', 'allow_skipped_campaign_sends',
            'create_subscriber_sub_group_pivot_table', 'record_private_audience_member_source', 'add_newsletter_engagement_segments',
            'create_organisation_subscriber_opt_outs'] as $suffix) {
            (require glob(database_path("migrations/*_{$suffix}.php"))[0])->up();
        }
        $product = Product::findOrFail($this->product);
        $product->update(['primary_collection_handle' => 'issues', 'blueprint_handle' => 'alpha']);
        $foreign = Product::create(['organisation_id' => $this->org, 'name' => 'Foreign', 'slug' => 'foreign',
            'product_type' => 'newsletter', 'primary_collection_handle' => 'issues', 'blueprint_handle' => 'other']);
        DB::table('collections')->insert(['handle' => 'issues', 'title' => 'Issues', 'settings' => '{}']);
        DB::table('blueprints')->insert(['namespace' => 'collections.issues', 'handle' => 'alpha',
            'data' => json_encode(\Symfony\Component\Yaml\Yaml::parseFile(resource_path('newsletter/standard-issue.yaml')), JSON_THROW_ON_ERROR)]);
        $group = DB::table('subscriber_groups')->insertGetId(['organisation_id' => $this->org, 'product_id' => $product->id,
            'collection_handle' => 'issues', 'name' => 'Readers', 'slug' => 'readers']);
        $segment = DB::table('subscriber_sub_groups')->insertGetId(['subscriber_group_id' => $group, 'name' => 'Weekly', 'slug' => 'weekly']);
        $subscriber = DB::table('subscribers')->insertGetId(['email' => 'reader@example.test']);
        DB::table('subscriber_sub_group')->insert(['subscriber_id' => $subscriber, 'subscriber_sub_group_id' => $segment]);
        $eligible = DB::table('subscribers')->insertGetId(['email' => 'eligible@example.test']);
        DB::table('subscriber_sub_group')->insert(['subscriber_id' => $eligible, 'subscriber_sub_group_id' => $segment]);
        $this->recipient->email('delivery-'.Str::uuid().'@example.test')->save();
        try {
            $code = $this->team->invite($this->admin, $this->org, $product->id, $this->recipient->email(), 'editor');
            $this->team->accept($this->recipient, $code);
            $this->actingAs($this->recipient);
            $issue = ['title' => 'Weekly issue', 'body' => 'First paragraph.'];
            $this->post(route('team.entry.create', $foreign), $issue)->assertForbidden();
            $this->post(route('team.entry.create', $product), $issue)->assertRedirect();
            $entry = \App\Models\EntryModel::sole();
            $this->assertFalse($entry->published);
            $this->assertSame('<p>First paragraph.</p>', $entry->data['content']);
            $this->patch(route('team.entry.title', [$product, $entry->id]), ['title' => 'New title', 'body' => 'Price < cost'])
                ->assertRedirect();
            $this->assertSame('<p>Price &lt; cost</p>', $entry->fresh()->data['content']);
            $draft = ['entry' => $entry->id, 'group' => $group, 'name' => 'Weekly', 'subject' => 'This week'];
            $create = route('team.campaign.draft', $product);
            $this->post($create, $draft)->assertRedirect();
            $campaign = \App\Models\Campaign::sole();
            $url = route('team.campaign.delivery', [$product, $campaign->id]);
            $send = ['group' => $group, 'action' => 'send', 'confirm' => '1'];
            $this->postJson($url, $send)->assertUnprocessable();
            $this->post(route('team.entry.publish', [$product, $entry->id]), ['confirm' => '1'])->assertRedirect();
            $this->assertTrue($entry->fresh()->published);
            $this->postJson($url, array_merge($send, ['confirm' => 0]))->assertUnprocessable();
            $this->postJson($url, array_merge($send, ['group' => $group + 1]))->assertUnprocessable();
            $this->post(route('team.campaign.delivery', [$foreign, $campaign->id]), $send)->assertForbidden();
            $this->actingAs($this->admin)->post($url, $send)->assertForbidden();
            $this->postJson(cp_route('newsletter.campaigns.send', $campaign), ['send_confirmation' => true])->assertForbidden();
            $this->putJson(cp_route('newsletter.campaigns.update', $campaign), ['action' => 'schedule'])->assertForbidden();
            $this->actingAs($this->recipient)->post($url, $send)->assertRedirect();
            $this->post($url, $send)->assertConflict();
            \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Newsletter\DispatchCampaignJob::class, 1);
            $job = new \App\Jobs\Newsletter\DispatchCampaignJob($campaign->id);
            $job->handle(app(\App\Services\Newsletter\AudienceResolver::class));
            $job->handle(app(\App\Services\Newsletter\AudienceResolver::class));
            \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Newsletter\SendNewsletterEmailJob::class, 2);
            $this->assertSame('sending', $campaign->fresh()->status);
            $allowed = \App\Models\CampaignSend::where('subscriber_id', $eligible)->sole();
            (new \App\Jobs\Newsletter\SendNewsletterEmailJob($allowed->id))->handle();
            $this->assertSame('sent', $allowed->fresh()->status);
            Mail::assertSent(\App\Mail\NewsletterMailable::class, fn ($mail) => $mail->hasTo('eligible@example.test'));
            $delivery = \App\Models\CampaignSend::where('subscriber_id', $subscriber)->sole();
            app(\App\Services\Newsletter\OrganisationMailOptOut::class)->set($this->org, $subscriber, true);
            (new \App\Jobs\Newsletter\SendNewsletterEmailJob($delivery->id))->handle();
            $this->assertSame('skipped', $delivery->fresh()->status);

            $this->post($create, $draft)->assertRedirect();
            $next = \App\Models\Campaign::latest('id')->first();
            $scheduled = array_merge($send, ['action' => 'schedule', 'scheduled_at' => now()->addHour()->format('Y-m-d\TH:i')]);
            $this->post(route('team.campaign.delivery', [$product, $next->id]), $scheduled)->assertRedirect();
            $this->assertSame('scheduled', $next->fresh()->status);
            $job = new \App\Jobs\Newsletter\DispatchCampaignJob($next->id);
            $job->handle(app(\App\Services\Newsletter\AudienceResolver::class));
            $this->assertSame('scheduled', $next->fresh()->status);
            $userId = DB::table('team_product_grants')->value('user_id');
            $this->team->disable($this->admin, $this->org, $userId);
            $renewed = $this->team->invite($this->admin, $this->org, $product->id, $this->recipient->email(), 'editor');
            $this->team->accept($this->recipient, $renewed);
            $this->travel(2)->hours();
            $job->handle(app(\App\Services\Newsletter\AudienceResolver::class));
            $this->assertSame('cancelled', $next->fresh()->status);

            $this->post($create, $draft)->assertRedirect();
            $scheduledCampaign = \App\Models\Campaign::latest('id')->first();
            $scheduled['scheduled_at'] = now()->addHour()->format('Y-m-d\TH:i');
            $this->post(route('team.campaign.delivery', [$product, $scheduledCampaign->id]), $scheduled)->assertRedirect();
            $this->travel(2)->hours();
            $this->artisan('campaigns:dispatch-scheduled')->assertSuccessful();
            $this->assertSame('scheduled', $scheduledCampaign->fresh()->status);
            (new \App\Jobs\Newsletter\DispatchCampaignJob($scheduledCampaign->id))->handle(app(\App\Services\Newsletter\AudienceResolver::class));
            $this->assertSame('sending', $scheduledCampaign->fresh()->status);
            $remaining = $scheduledCampaign->sends()->sole();
            config(['platform.organisation_team_enabled' => false]);
            (new \App\Jobs\Newsletter\SendNewsletterEmailJob($remaining->id))->handle();
            $this->assertSame('skipped', $remaining->fresh()->status);
            Mail::assertSentCount(1);
        } finally {
            $this->recipient->delete();
        }
    }

    public function test_product_workspace_confines_draft_changes_and_editorial_views_to_current_grants(): void
    {
        foreach (['create_campaign_audiences_table', 'create_email_templates_table', 'create_subscriber_sub_groups_table', 'create_product_forms_table',
            'add_ownership_columns_to_product_owned_records', 'add_private_newsletter_audiences', 'add_collection_handle_to_subscriber_groups_table',
            'add_archive_columns_to_audience_structures'] as $suffix) {
            (require glob(database_path("migrations/*_{$suffix}.php"))[0])->up();
        }
        $product = Product::findOrFail($this->product);
        $product->update(['primary_collection_handle' => 'news', 'blueprint_handle' => 'alpha']);
        $other = Product::create(['organisation_id' => $this->org, 'name' => 'Other product', 'slug' => 'other', 'product_type' => 'newsletter',
            'primary_collection_handle' => 'news', 'blueprint_handle' => 'other']);
        DB::table('collections')->insert(['handle' => 'news', 'title' => 'News', 'settings' => '{}']);
        foreach (['alpha', 'other'] as $handle) {
            DB::table('blueprints')->insert(['handle' => $handle, 'namespace' => 'collections.news', 'data' => '{"fields":[]}']);
        }
        $entry = \App\Models\EntryModel::create(['collection' => 'news', 'blueprint' => 'alpha', 'site' => 'default',
            'slug' => 'alpha-story', 'published' => false, 'data' => ['title' => 'Alpha story']]);
        $foreignEntry = \App\Models\EntryModel::create(['collection' => 'news', 'blueprint' => 'other', 'site' => 'default',
            'slug' => 'foreign-story', 'published' => false, 'data' => ['title' => 'Foreign story']]);
        $campaign = ['organisation_id' => $this->org, 'product_id' => $product->id, 'collection' => 'news', 'name' => 'March',
            'subject' => 'Original subject', 'from_email' => 'fixture@example.test', 'from_name' => 'Fixture', 'entry_id' => $entry->id];
        $id = DB::table('campaigns')->insertGetId($campaign);
        $mismatch = DB::table('campaigns')->insertGetId(array_merge($campaign, ['entry_id' => $foreignEntry->id, 'name' => 'Foreign issue']));
        $group = DB::table('subscriber_groups')->insertGetId(['organisation_id' => $this->org, 'product_id' => $product->id,
            'collection_handle' => 'news', 'name' => 'Readers', 'slug' => 'readers']);
        $form = DB::table('product_forms')->insertGetId(['organisation_id' => $this->org, 'product_id' => $product->id,
            'name' => 'Signup', 'slug' => 'signup', 'mode' => 'subscription', 'template_family' => 'basic', 'field_definitions' => '[]', 'status' => 'draft']);

        $this->recipient->assignRole('scoped_operator');
        $this->team->accept($this->recipient, $this->invite());
        $this->actingAs($this->recipient)->get(route('team.product', $product))->assertOk()->assertSee('March')
            ->assertSee('alpha-story')->assertDontSee('foreign-story')->assertDontSee('Foreign issue')->assertDontSee('Save description');
        $this->get(route('team.entry', [$product, $entry->id]))->assertOk()->assertSee('Alpha story');
        $this->get(cp_route('collections.entries.edit', ['news', $entry->id]))->assertRedirect(route('team.entry', [$product, $entry->id]));
        $this->getJson(cp_route('collections.entries.edit', ['news', $foreignEntry->id]))->assertForbidden();
        $this->patchJson(cp_route('collections.entries.update', ['news', $entry->id]), ['published' => true])->assertForbidden();
        $title = route('team.entry.title', [$product, $entry->id]);
        $this->patch($title, ['title' => 'Renamed story', 'published' => true, 'blueprint' => 'other'])->assertRedirect(route('team.entry', [$product, $entry->id]));
        $this->assertSame('Renamed story', $entry->fresh()->data['title']);
        $this->assertFalse($entry->fresh()->published);
        $this->assertSame('alpha', $entry->fresh()->blueprint);
        $this->get(route('team.entry', [$product, $foreignEntry->id]))->assertNotFound();
        $this->get(route('team.product', $other))->assertForbidden();
        $url = route('team.campaign.subject', [$product, $id]);
        $this->patch($url, ['subject' => 'Edited', 'status' => 'sent'])->assertRedirect(route('team.product', $product));
        $this->assertDatabaseHas('campaigns', ['id' => $id, 'subject' => 'Edited', 'status' => 'draft']);
        $this->patch(route('team.campaign.subject', [$product, $mismatch]), ['subject' => 'Wrong'])->assertNotFound();
        $groupUrl = route('team.audience.description', [$product, $group]);
        $formUrl = route('team.form.headline', [$product, $form]);
        $this->patch($groupUrl, ['description' => 'Changed'])->assertForbidden();
        $this->patch($formUrl, ['headline' => 'Changed'])->assertForbidden();

        $grants = DB::table('team_product_grants')->where('product_id', $product->id);
        $grants->update(['role' => 'manager']);
        $this->get(route('team.product', $product))->assertOk()->assertSee('Readers')->assertSee('Signup');
        $this->patch($groupUrl, ['description' => 'Changed', 'audience_scope' => 'organisation_private'])->assertRedirect();
        $this->patch($formUrl, ['headline' => 'Changed', 'status' => 'published'])->assertRedirect();
        $this->assertDatabaseHas('subscriber_groups', ['id' => $group, 'description' => 'Changed', 'audience_scope' => 'product_public']);
        $this->assertDatabaseHas('product_forms', ['id' => $form, 'headline' => 'Changed', 'status' => 'draft']);
        DB::table('subscriber_groups')->where('id', $group)->update(['audience_scope' => 'organisation_private']);
        DB::table('product_forms')->where('id', $form)->update(['status' => 'published']);
        $this->patch($groupUrl, ['description' => 'Wrong'])->assertNotFound();
        $this->patch($formUrl, ['headline' => 'Wrong'])->assertNotFound();
        $grants->update(['role' => 'analyst']);
        $this->patch($url, ['subject' => 'Wrong'])->assertForbidden();
        $this->get(route('team.entry', [$product, $entry->id]))->assertForbidden();
        $grants->update(['active' => false]);
        $this->get(route('team.product', $product))->assertForbidden();
        $grants->update(['active' => true, 'role' => 'editor']);
        $other->update(['blueprint_handle' => 'alpha']);
        $this->get(route('team.entry', [$product, $entry->id]))->assertNotFound();
        $this->patch($url, ['subject' => 'Ambiguous'])->assertNotFound();
        $other->update(['blueprint_handle' => 'other']);
        $entry->update(['published' => true]);
        $this->patch($title, ['title' => 'Published mutation'])->assertNotFound();
        $product->update(['status' => 'inactive']);
        $this->get(route('team.product', $product))->assertForbidden();
        $this->getJson(cp_route('assets.index'))->assertForbidden();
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
