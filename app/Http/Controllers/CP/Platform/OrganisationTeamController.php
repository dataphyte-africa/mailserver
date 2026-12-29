<?php

namespace App\Http\Controllers\CP\Platform;

use App\Models\Organisation;
use App\Services\Platform\OrganisationTeam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrganisationTeamController
{
    public function index(Request $request, int $organisation, OrganisationTeam $team)
    {
        $team->admin($request->user(), $organisation);
        $org = Organisation::findOrFail($organisation);
        $products = $org->products()->where('status', 'active')->orderBy('name')->get();
        $invites = DB::table('team_invitations')->where('organisation_id', $organisation)
            ->where('status', 'pending')->where('expires_at', '>', now())->get(['id', 'email', 'role', 'product_id']);
        $members = DB::table('team_product_grants as grants')->join('users', 'users.id', '=', 'grants.user_id')
            ->where('grants.organisation_id', $organisation)->where('grants.active', true)
            ->orderBy('users.email')->get(['users.email', 'users.id', 'grants.role', 'grants.product_id'])->groupBy('id');

        return view('platform.cp.team.index', compact('org', 'products', 'invites', 'members'));
    }

    public function invite(Request $request, int $organisation, OrganisationTeam $team)
    {
        $team->admin($request->user(), $organisation);
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'product_id' => ['required', 'integer'],
            'role' => ['required', Rule::in(['editor'])]]);
        $token = $team->invite($request->user(), $organisation, $data['product_id'], $data['email'], $data['role']);

        return response()->view('platform.cp.team.issued', compact('token'))->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, int $organisation, int $invite, OrganisationTeam $team)
    {
        $team->revoke($request->user(), $organisation, $invite);

        return redirect(cp_route('org-team.index', $organisation));
    }

    public function disable(Request $request, int $organisation, int $member, OrganisationTeam $team)
    {
        $team->disable($request->user(), $organisation, $member);

        return redirect(cp_route('org-team.index', $organisation));
    }

    public function workspace(Request $request, OrganisationTeam $team, \App\Services\Platform\CpOperatorScope $scope)
    {
        $managed = $team->managedProducts($request->user())->get();
        return response()->view('platform.cp.team.workspace', [
            'managerOrganisation' => $scope->managerOrganisationId($request->user()),
            'products' => $managed->concat($team->assignedProducts($request->user())->get())->unique('id'),
        ])
            ->header('Cache-Control', 'no-store');
    }

    public function accept(Request $request, OrganisationTeam $team)
    {
        $token = $request->input('invitation_code');
        abort_unless(is_string($token) && strlen($token) === 64, 403);
        $team->accept($request->user(), $token);

        return redirect()->route('team.workspace');
    }
}
