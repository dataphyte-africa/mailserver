<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $group->name }} subscribers</title></head>
<body><main>
<a href="{{ route('team.product', $product) }}">{{ $product->name }}</a>
<h1>{{ $group->name }} subscribers</h1>
@if(session('success'))<p role="status">{{ session('success') }}</p>@endif
@if($members->isEmpty())
<p>No active subscriptions on this page.</p>
@else
<table><thead><tr><th scope="col">Email</th><th scope="col">Preference</th><th scope="col">Action</th></tr></thead><tbody>
@foreach($members as $member)
<tr><td>{{ $member->email }}</td><td>{{ $member->preference }}</td><td>
<form method="POST" action="{{ route('team.members.destroy', [$product, $group->id, $member->id]) }}">
    @csrf @method('DELETE')
    <button aria-label="Remove {{ $member->email }} from {{ $member->preference }}">Remove from preference</button>
</form></td></tr>
@endforeach
</tbody></table>
@endif
{{ $members->links() }}
</main></body></html>
