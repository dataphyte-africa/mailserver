<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $product->name }}</title></head><body><main>
<a href="{{ route('team.workspace') }}">Assigned products</a>
<h1>{{ $product->name }}</h1>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if($entries)
<h2>Entries</h2>
@if($deliver)
@if($product->default_template_family === 'standard_issue')<p><a href="{{ route('team.entry.import.form', $product) }}">Import a Google Docs DOCX as a draft</a></p>@endif
<form method="POST" action="{{ route('team.entry.create', $product) }}">@csrf
<label>Issue title <input name="title" required maxlength="255"></label>
<label>Body <textarea name="body" required maxlength="50000"></textarea></label><button>Create draft issue</button></form>
@endif
<ul>@forelse($entries as $entry)<li><a href="{{ route('team.entry', [$product, $entry->id]) }}">{{ $entry->slug }}</a></li>
@empty <li>No entries.</li> @endforelse</ul>{{ $entries->links() }}
@endif
<h2>Campaigns</h2>
@forelse($campaigns as $campaign)
<h3>{{ $campaign->name }}</h3><p>{{ $campaign->status }}</p>
@if($editSubject && $campaign->status === 'draft')
<form method="POST" action="{{ route('team.campaign.subject', [$product, $campaign->id]) }}">@csrf @method('PATCH')
<label>Subject <input name="subject" maxlength="255" required value="{{ $campaign->subject }}"></label><button>Save subject</button></form>
@if($deliver && $campaign->entry_id && $campaign->audiences->count() === 1 &&
    $campaign->audiences->first()->send_to_all &&
    $campaign->audiences->first()->targetable_type === (new \App\Models\SubscriberGroup)->getMorphClass() &&
    $deliveryGroups->has($campaign->audiences->first()->targetable_id))
@php($groupId = $campaign->audiences->first()->targetable_id)
<form method="POST" action="{{ route('team.campaign.delivery', [$product, $campaign->id]) }}">@csrf
<p><a href="{{ route('team.entry', [$product, $campaign->entry_id]) }}">Review issue</a></p>
<input type="hidden" name="group" value="{{ $groupId }}">
<label>From email (optional)<input type="email" name="from_email" maxlength="255" value="{{ $campaign->from_email }}" placeholder="{{ $campaign->sender()['from_email'] }}"></label>
<label><input type="checkbox" name="confirm" value="1" required> Deliver to eligible subscribers in {{ $deliveryGroups[$groupId] }}</label>
<button name="action" value="send">Send now</button>
<label>Scheduled time ({{ config('app.timezone') }}) <input type="datetime-local" name="scheduled_at"></label>
<button name="action" value="schedule">Schedule</button></form>
@endif
@else <p>{{ $campaign->subject }}</p> @endif
@empty <p>No campaigns.</p> @endforelse
{{ $campaigns->links() }}
@if($audiences)
<h2>Product audiences</h2>
@forelse($audiences as $audience)
<a href="{{ route('team.members.index', [$product, $audience->id]) }}">Subscribers in {{ $audience->name }}</a>
<form method="POST" action="{{ route('team.audience.description', [$product, $audience->id]) }}">@csrf @method('PATCH')
<label>{{ $audience->name }} description <textarea name="description" required maxlength="2000">{{ $audience->description }}</textarea></label><button>Save description</button></form>
@empty <p>No product audiences.</p> @endforelse {{ $audiences->links() }}
@endif
@if($forms)
<h2>Draft forms</h2>
@forelse($forms as $form)
<form method="POST" action="{{ route('team.form.headline', [$product, $form->id]) }}">@csrf @method('PATCH')
<label>{{ $form->name }} headline <input name="headline" required maxlength="255" value="{{ $form->headline }}"></label><button>Save headline</button></form>
@empty <p>No draft forms.</p> @endforelse {{ $forms->links() }}
@endif
@if($uploadBanner)
<h2>Issue banner</h2>
@if(session('team_banner_url'))<p role="status">Uploaded image URL <a href="{{ session('team_banner_url') }}">{{ session('team_banner_url') }}</a></p>@endif
<form method="POST" action="{{ route('team.assets.upload', $product) }}" enctype="multipart/form-data">
@csrf <label>Banner image (150 KB maximum) <input type="file" name="banner" required accept="image/png,image/jpeg,image/webp,image/gif"></label>
<button>Upload and get image URL</button></form>
@endif
</main></body></html>
