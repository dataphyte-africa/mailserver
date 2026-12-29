<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $record->slug }}</title></head><body><main>
<a href="{{ route('team.product', $product) }}">{{ $product->name }}</a>
<h1>{{ $record->data['title'] ?? $record->slug }}</h1>
<p>{{ $record->published ? 'Published' : 'Draft' }} · {{ $record->slug }}</p>
@if($editTitle)
<form method="POST" action="{{ route('team.entry.title', [$product, $entry]) }}">@csrf @method('PATCH')
<label>Draft title <input name="title" maxlength="255" required value="{{ $record->data['title'] ?? '' }}"></label><button>Save title</button>
</form>
@endif
</main></body></html>
