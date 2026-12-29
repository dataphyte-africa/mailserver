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
    <input type="hidden" name="role" value="editor">
    <button class="btn" type="submit">Invite Editor</button>
</form>
<h2>Pending invitations</h2>
@forelse($invites as $invite)
<form class="card" method="POST" action="{{ cp_route('org-team.revoke', [$org->id, $invite->id]) }}">
    @csrf @method('DELETE')
    {{ $invite->email }} · {{ $products->find($invite->product_id)?->name ?? 'Inactive product' }} · {{ \App\Services\Platform\OrganisationTeam::roleLabel($invite->role) }}
    @if($invite->role !== \App\Services\Platform\OrganisationTeam::EDITOR) · Reissue as Editor to activate @endif
    <button class="btn">Revoke invitation</button>
</form>
@empty <p>No pending invitations.</p> @endforelse
<h2>Product team members</h2>
@forelse($members as $id => $grants)
<form class="card" method="POST" action="{{ cp_route('org-team.disable', [$org->id, $id]) }}">
    @csrf @method('DELETE')
    {{ $grants->first()->email }}
    @foreach($grants as $grant)<div>{{ $products->find($grant->product_id)?->name ?? 'Inactive product' }} · {{ \App\Services\Platform\OrganisationTeam::roleLabel($grant->role) }}</div>@endforeach
    <button class="btn">Disable access in {{ $org->name }}</button>
</form>
@empty <p>No product team members.</p> @endforelse
@endsection
