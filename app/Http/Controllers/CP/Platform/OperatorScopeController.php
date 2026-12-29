<?php

namespace App\Http\Controllers\CP\Platform;

use App\Contracts\Authorization\StatamicUserIdentityBridgeInterface;
use App\Models\Organisation;
use App\Models\OrganisationUserScope;
use App\Models\Product;
use App\Services\Platform\CpOperatorScope;
use App\Services\Platform\OrganisationTeam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Statamic\Facades\User as StatamicUser;

class OperatorScopeController
{
    public function index(Request $request)
    {
        abort_unless(app(CpOperatorScope::class)->isSuper($request->user()), 403);

        $users = StatamicUser::all()->filter(fn ($user) => ! $user->isSuper())->sortBy('email');
        $selectedUserId = $request->query('user');
        $selectedUser = $selectedUserId
            ? $users->first(fn ($user) => $user->id() === $selectedUserId)
            : $users->first();
        abort_if($selectedUserId && ! $selectedUser, 404);

        $identity = $selectedUser
            ? \App\Models\User::query()->where('statamic_user_id', $selectedUser->id())
                ->with('organisationScopes')->first()
            : null;

        return view('platform.cp.operator-scopes.index', [
            'users' => $users,
            'selectedUser' => $selectedUser,
            'identity' => $identity,
            'organisations' => Organisation::query()->where('status', 'active')->orderBy('name')->get(),
            'products' => Product::query()->with('organisation')->where('status', 'active')
                ->whereHas('organisation', fn ($q) => $q->where('status', 'active'))->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, string $userId, StatamicUserIdentityBridgeInterface $identity): RedirectResponse
    {
        abort_unless(app(CpOperatorScope::class)->isSuper($request->user()), 403);

        $statamicUser = StatamicUser::find($userId);
        abort_unless($statamicUser && ! $statamicUser->isSuper(), 404);

        $data = $request->validate([
            'admin_organisation_ids' => ['sometimes', 'array'],
            'admin_organisation_ids.*' => ['integer', 'distinct', Rule::exists('organisations', 'id')->where('status', 'active')],
            'organisation_ids' => ['array'],
            'organisation_ids.*' => ['integer', 'distinct', Rule::exists('organisations', 'id')->where('status', 'active')],
        ]);

        $organisationIds = array_map('intval', $data['organisation_ids'] ?? []);

        $adminIds = array_map('intval', $data['admin_organisation_ids'] ?? []);
        abort_if(array_diff($adminIds, $organisationIds) !== [], 422);

        DB::transaction(function () use ($request, $identity, $statamicUser, $organisationIds, $adminIds): void {
            $target = $identity->provision($statamicUser);
            $granter = $identity->resolve($request->user());
            $existing = $target->organisationScopes()->lockForUpdate()->get()->keyBy('organisation_id');
            $team = app(OrganisationTeam::class);

            foreach (array_unique([...$existing->keys()->all(), ...$organisationIds]) as $id) {
                $old = $existing->get($id);
                $enabled = in_array($id, $organisationIds, true);
                $role = $old?->scope_role ?? 'organisation_operator';
                if (in_array($id, $adminIds, true)) {
                    $role = 'organisation_admin';
                } elseif ($enabled && $role === 'organisation_admin' && ($request->boolean('edit_admin_roles') || $old?->status !== 'active')) {
                    $role = 'organisation_operator';
                }
                $state = ['scope_role' => $role, 'status' => $enabled ? 'active' : 'inactive'];
                $before = $old?->only('scope_role', 'status');
                if ($state === $before) {
                    continue;
                }
                OrganisationUserScope::updateOrCreate(['organisation_id' => $id, 'user_id' => $target->id],
                    $state + ['granted_by' => $granter?->id]);
                $team->audit($request->user(), $id, null, $statamicUser->id(), 'delegation_changed', $before, $state);
                if ($old?->scope_role === 'organisation_admin' && ($role !== 'organisation_admin' || ! $enabled)) {
                    $team->revokeIssuedBy($request->user(), $id, $target->id);
                }
            }
        });

        return redirect(cp_route('operator-scopes.index', ['user' => $statamicUser->id()]))
            ->with('success', 'Operator access updated.');
    }
}
