<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Assigned products</title></head>
<body><main>
<h1>Assigned products</h1>
<ul>@forelse($products as $product)
    <li>{{ $product->organisation }} · <a href="{{ route('team.product', $product->id) }}">{{ $product->name }}</a> · {{ $product->role }}</li>
@empty <li>You have no active product assignments.</li> @endforelse</ul>
<form method="POST" action="{{ route('team.accept') }}">
    @csrf
    <label>Invitation code <input name="invitation_code" required maxlength="64" autocomplete="off"></label>
    <button>Accept invitation</button>
</form>
<a href="{{ cp_route('logout') }}">Sign out</a>
</main></body></html>
