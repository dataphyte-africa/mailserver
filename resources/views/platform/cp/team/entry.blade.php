<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $record->slug }}</title></head><body><main>
<a href="{{ route('team.product', $product) }}">{{ $product->name }}</a>
<h1>{{ $record->data['title'] ?? $record->slug }}</h1>
@if($body !== null && $body !== '')<div style="white-space: pre-wrap">{{ $body }}</div>@endif
@if($richPreview !== null)
<h2>Imported issue preview</h2>
<p>Read-only preview. To revise rich content, update the DOCX and import a new draft.</p>
<iframe title="Imported issue preview" sandbox srcdoc="{{ $richPreview }}" style="width:100%;min-height:700px;border:1px solid #ccc"></iframe>
@endif
<p>{{ $record->published ? 'Published' : 'Draft' }} · {{ $record->slug }}</p>
@if($editTitle)
<form method="POST" action="{{ route('team.entry.title', [$product, $entry]) }}">@csrf @method('PATCH')
<label>Draft title <input name="title" maxlength="255" required value="{{ $record->data['title'] ?? '' }}"></label>
@if($editBody)<label>Body <textarea name="body" maxlength="50000">{{ $body }}</textarea></label>@endif
<button>Save draft</button>
</form>
@endif
@if($publish && ! $record->published)
<form method="POST" action="{{ route('team.entry.publish', [$product, $entry]) }}">@csrf
<label><input type="checkbox" name="confirm" value="1" required> Publish this issue</label><button>Publish</button></form>
@endif
@if($publish && $deliveryGroups->isNotEmpty())
<h2>Draft a campaign</h2>
<form method="POST" action="{{ route('team.campaign.draft', $product) }}">@csrf
<input type="hidden" name="entry" value="{{ $entry }}">
<label>Campaign name <input name="name" required maxlength="255"></label>
<label>Subject <input name="subject" required maxlength="255"></label>
<label>Audience <select name="group" required>@foreach($deliveryGroups as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
<button>Create campaign draft</button></form>
@endif
</main></body></html>
