@extends('statamic::layout')
@section('title', 'Organisation Team')
@section('content')
<h1>{{ $org->name }} team</h1>
@if($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
<form class="card my-4" method="POST" action="{{ cp_route('org-team.invite', $org->id) }}">
    @csrf
    <h2>Invite to a product</h2>
    <label>Email <input type="email" name="email" required></label>
    <label>Product <select name="product_id" required>
        @foreach($products as $product)<option value="{{ $product->id }}">{{ $product->name }}</option>@endforeach
    </select></label>
    <label>Role <select name="role" required>
        @foreach(\App\Services\Platform\OrganisationTeam::ROLES as $role)<option>{{ $role }}</option>@endforeach
    </select></label>
    <button class="btn" type="submit">Create invitation</button>
</form>
<h2>Pending invitations</h2>
@forelse($invites as $invite)
<form class="card" method="POST" action="{{ cp_route('org-team.revoke', [$org->id, $invite->id]) }}">
    @csrf @method('DELETE')
    {{ $invite->email }} · {{ $products->find($invite->product_id)?->name ?? 'Inactive product' }} · {{ $invite->role }}
    <button class="btn">Revoke invitation</button>
</form>
@empty <p>No pending invitations.</p> @endforelse
<h2>Product team members</h2>
@forelse($members as $id => $grants)
<form class="card" method="POST" action="{{ cp_route('org-team.disable', [$org->id, $id]) }}">
    @csrf @method('DELETE')
    {{ $grants->first()->email }}
    @foreach($grants as $grant)<div>{{ $products->find($grant->product_id)?->name ?? 'Inactive product' }} · {{ $grant->role }}</div>@endforeach
    <button class="btn">Disable access in {{ $org->name }}</button>
</form>
@empty <p>No product team members.</p> @endforelse
@endsection
