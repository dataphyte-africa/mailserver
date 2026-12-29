<?php

namespace App\Services\Platform;

use App\Contracts\Authorization\StatamicUserIdentityBridgeInterface;
use App\Models\Organisation;
use App\Models\OrganisationUserScope;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Statamic\Contracts\Auth\User as Operator;
use Statamic\Facades\User as StatamicUser;

class OrganisationTeam
{
    // A distinct stored value prevents old editor grants or codes from acquiring delivery rights.
    public const EDITOR = 'campaign_editor';
    private const LEGACY_ROLES = ['manager', 'editor', 'reviewer', 'approver', 'sender', 'analyst'];

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            self::EDITOR => 'Editor',
            'organisation_admin' => 'Manager',
            default => ucfirst($role).' (legacy product role)',
        };
    }

    public function __construct(private StatamicUserIdentityBridgeInterface $identity, private CpOperatorScope $scope) {}

    public function admin(Operator $actor, int $org): User
    {
        $user = $this->identity->resolve($actor);
        abort_unless($user && $this->scope->activeOrganisationId($actor) === $org, 403);
        $this->requireAdminGrant($user->id, $org);

        return $user;
    }

    private function requireAdminGrant(int $user, int $org): void
    {
        abort_unless(OrganisationUserScope::where(['user_id' => $user, 'organisation_id' => $org,
            'scope_role' => 'organisation_admin', 'status' => 'active'])->lockForUpdate()->first(), 403);
    }

    private function lockOrganisation(int $org): void
    {
        Organisation::whereKey($org)->where('status', 'active')->lockForUpdate()->firstOrFail();
    }

    private function product(int $org, int $product): void
    {
        Product::whereKey($product)->where('organisation_id', $org)->where('status', 'active')->lockForUpdate()->firstOrFail();
    }

    public function invite(Operator $actor, int $org, int $product, string $email, string $role): string
    {
        return DB::transaction(function () use ($actor, $org, $product, $email, $role) {
            $this->lockOrganisation($org);
            $inviter = $this->admin($actor, $org);
            $this->product($org, $product);
            abort_unless($role === 'editor', 422);
            $role = self::EDITOR;
            $email = Str::lower(trim($email));
            abort_if($email === Str::lower($actor->email()), 403);
            $key = ['organisation_id' => $org, 'product_id' => $product, 'email' => $email];
            foreach (DB::table('team_invitations')->where($key)->where('status', 'pending')->get() as $old) {
                $this->closeInvite($actor, $old, 'reissued');
            }
            $token = Str::random(64);
            $id = DB::table('team_invitations')->insertGetId($key + [
                'inviter_id' => $inviter->id, 'role' => $role, 'status' => 'pending',
                'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(2),
            ]);
            $this->audit($actor, $org, $product, $email, 'invited', null, ['invitation' => $id, 'role' => $role]);

            return $token;
        });
    }

    public function accept(Operator $actor, string $token): void
    {
        $digest = hash('sha256', $token);
        $org = DB::table('team_invitations')->where('token_hash', $digest)->value('organisation_id');
        abort_unless($org, 403);
        DB::transaction(function () use ($actor, $digest, $org) {
            $this->lockOrganisation($org);
            $invite = DB::table('team_invitations')->where('token_hash', $digest)->where('status', 'pending')
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($invite && $invite->email === Str::lower(trim($actor->email())) && ! $actor->isSuper(), 403);
            $this->requireAdminGrant($invite->inviter_id, $org);
            $inviterId = User::whereKey($invite->inviter_id)->value('statamic_user_id');
            $inviter = $inviterId ? StatamicUser::find($inviterId) : null;
            abort_unless($inviter && ! $inviter->isSuper() && $inviter->hasPermission('access cp'), 403);
            $this->product($org, $invite->product_id);
            abort_unless($invite->role === self::EDITOR, 403);
            // Linking an existing unclaimed identity can also activate its unrelated legacy grants.
            abort_if(User::whereRaw('lower(email) = ?', [$invite->email])->whereNull('statamic_user_id')->lockForUpdate()->first(), 403);
            $target = $this->identity->provision($actor);
            // A bounded grant must never silently replace an existing organisation-wide delegation.
            abort_if($target->id === $invite->inviter_id || OrganisationUserScope::where([
                'organisation_id' => $org, 'user_id' => $target->id, 'status' => 'active',
            ])->lockForUpdate()->first(), 403);
            $key = ['organisation_id' => $org, 'product_id' => $invite->product_id, 'user_id' => $target->id];
            $before = DB::table('team_product_grants')->where($key)->first(['role', 'active']);
            $grant = ['role' => $invite->role, 'active' => true, 'authorizing_invitation_id' => $invite->id];
            DB::table('team_product_grants')->updateOrInsert($key, $grant);
            DB::table('team_invitations')->where('id', $invite->id)->update(['status' => 'accepted']);
            $this->audit($actor, $org, $invite->product_id, $actor->id(), 'accepted', $before,
                $grant + ['invitation' => $invite->id]);
        });
    }

    public function revoke(Operator $actor, int $org, int $id): void
    {
        DB::transaction(function () use ($actor, $org, $id) {
            $this->lockOrganisation($org);
            $this->admin($actor, $org);
            $invite = DB::table('team_invitations')->where(['id' => $id, 'organisation_id' => $org, 'status' => 'pending'])->first();
            abort_unless($invite, 404);
            $this->closeInvite($actor, $invite, 'revoked');
        });
    }

    public function revokeIssuedBy(Operator $actor, int $org, int $inviter): void
    {
        foreach (DB::table('team_invitations')->where([
            'organisation_id' => $org, 'inviter_id' => $inviter, 'status' => 'pending',
        ])->lockForUpdate()->get() as $invite) {
            $this->closeInvite($actor, $invite, 'revoked');
        }
    }

    private function closeInvite(Operator $actor, object $invite, string $action): void
    {
        DB::table('team_invitations')->where('id', $invite->id)->update(['status' => $action]);
        $this->audit($actor, $invite->organisation_id, $invite->product_id, $invite->email, $action,
            ['invitation' => $invite->id, 'status' => 'pending', 'role' => $invite->role], ['status' => $action]);
    }

    public function disable(Operator $actor, int $org, int $user): void
    {
        DB::transaction(function () use ($actor, $org, $user) {
            $this->lockOrganisation($org);
            $admin = $this->admin($actor, $org);
            $grants = DB::table('team_product_grants')->where(['organisation_id' => $org, 'user_id' => $user, 'active' => true]);
            abort_unless((clone $grants)->exists(), 404);
            $target = User::findOrFail($user);
            $account = StatamicUser::find($target->statamic_user_id);
            abort_if($admin->id === $user || $account?->isSuper() || OrganisationUserScope::where([
                'organisation_id' => $org, 'user_id' => $user, 'status' => 'active',
            ])->lockForUpdate()->first(), 403);
            foreach ((clone $grants)->get() as $grant) {
                $this->audit($actor, $org, $grant->product_id, $target->statamic_user_id, 'disabled',
                    ['role' => $grant->role, 'active' => true], ['active' => false]);
            }
            $grants->update(['active' => false]);
            foreach (DB::table('team_invitations')->where(['organisation_id' => $org, 'status' => 'pending'])
                ->whereIn('email', array_filter([$target->email, Str::lower($account?->email() ?? '')]))->get() as $invite) {
                $this->closeInvite($actor, $invite, 'revoked');
            }
        });
    }

    public function audit(Operator $actor, int $org, ?int $product, string $target, string $action, mixed $before, mixed $after): void
    {
        $correlation = request()->attributes->get('team_correlation') ?? (string) Str::uuid();
        request()->attributes->set('team_correlation', $correlation);
        DB::table('team_access_events')->insert([
            'correlation_id' => $correlation,
            'organisation_id' => $org, 'product_id' => $product, 'actor' => $actor->id(), 'target' => $target,
            'action' => $action, 'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function managedProducts(Operator $actor)
    {
        return DB::table('products')->join('organisations', 'organisations.id', '=', 'products.organisation_id')
            ->join('organisation_user_scope as managers', 'managers.organisation_id', '=', 'organisations.id')
            ->where('managers.user_id', $this->identity->resolve($actor)?->id)->where('managers.status', 'active')
            ->where('managers.scope_role', 'organisation_admin')->where('organisations.id', $this->scope->activeOrganisationId($actor))
            ->where('organisations.status', 'active')->where('products.status', 'active')
            ->select('organisations.id as organisation_id', 'organisations.name as organisation', 'products.name', 'products.id', 'managers.scope_role as role');
    }

    public function assignedProducts(Operator $actor)
    {
        return DB::table('team_product_grants as grants')->join('products', 'products.id', '=', 'grants.product_id')
            ->join('organisations', 'organisations.id', '=', 'grants.organisation_id')
            ->whereColumn('products.organisation_id', 'grants.organisation_id')->where('organisations.status', 'active')
            ->where('products.status', 'active')->where('grants.active', true)->whereIn('grants.role', [self::EDITOR, ...self::LEGACY_ROLES])
            ->where('grants.user_id', $this->identity->resolve($actor)?->id)
            ->select('organisations.name as organisation', 'products.name', 'products.id', 'grants.role', 'grants.id as grant_id', 'grants.authorizing_invitation_id')->orderBy('products.name');
    }
}
