<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Assigned products</title></head>
<body><main>
<h1>Assigned products</h1>
@if($managerOrganisation)
<nav><a href="{{ cp_route('org-team.index', $managerOrganisation) }}">Manage organisation team</a>
<a href="{{ cp_route('newsletter-setup.show', $managerOrganisation) }}">Manage newsletter setup</a></nav>
@endif
<ul>@forelse($products as $product)
    <li>{{ $product->organisation }} · <a href="{{ route('team.product', $product->id) }}">{{ $product->name }}</a> · {{ \App\Services\Platform\OrganisationTeam::roleLabel($product->role) }}</li>
@empty <li>You have no active product assignments.</li> @endforelse</ul>
<form method="POST" action="{{ route('team.accept') }}">
    @csrf
    <label>Invitation code <input name="invitation_code" required maxlength="64" autocomplete="off"></label>
    <button>Accept invitation</button>
</form>
<a href="{{ cp_route('logout') }}">Sign out</a>
</main></body></html>
