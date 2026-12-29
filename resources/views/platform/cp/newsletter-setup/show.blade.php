@extends('statamic::layout')
@section('title', 'Set up newsletter')
@section('content')
<h1 class="mb-4">Set up newsletter for {{ $organisation->name }}</h1>
@if(session('success')) <p role="status">{{ session('success') }}</p> @endif
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
@if($product = $organisation->products()->find(session('setup_product_id')))
    <a class="btn mb-4" href="{{ cp_route('collections.entries.create', [$product->primary_collection_handle, \Statamic\Facades\Site::selected()->handle(), 'blueprint' => $product->blueprint_handle]) }}">Write an issue</a>
@endif
<form class="card mb-4" method="POST" action="{{ cp_route('newsletter-setup.store', $organisation) }}">
    @csrf
    <label for="publication-name">Publication name</label>
    <input class="input-text mb-4" id="publication-name" name="name" required maxlength="160" value="{{ old('name') }}">
    <label for="publication-description">Reader-facing description</label>
    <textarea class="input-text mb-4" id="publication-description" name="description" required maxlength="2000">{{ old('description') }}</textarea>
    <h3>Inherited branding</h3>
    <div class="p-4 mb-4" style="border-left:6px solid {{ $organisation->brand_primary_color ?: '#274472' }}">
        @if($bannerUrl)<img src="{{ $bannerUrl }}" alt="{{ $organisation->name }} banner" style="max-width:100%;max-height:140px">@endif
        <strong>{{ $organisation->name }}</strong>
    </div>
    <button type="submit" class="btn-primary">Create newsletter product</button>
</form>
@include('platform.cp.newsletter-setup.signup', ['canManage' => true])
@endsection
