@extends('statamic::layout')
@section('title', 'Add newsletter organisation')
@section('content')
<h1 class="mb-4">Add newsletter organisation</h1>
<form method="post" action="{{ cp_route('newsletter-setup.organisations.store') }}" class="card">
    @csrf
    <label for="organisation-name">Organisation name</label>
    <input id="organisation-name" name="name" class="input-text mb-4" value="{{ old('name') }}" required maxlength="160">
    @error('name')<p role="alert">{{ $message }}</p>@enderror
    <button class="btn-primary" type="submit">Continue to newsletter setup</button>
</form>
@endsection
