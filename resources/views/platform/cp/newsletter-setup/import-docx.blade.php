@extends('statamic::layout')
@section('title', 'Import issue for '.$product->name)
@section('content')
<style>
    .newsletter-docx-upload { padding: 1.5rem; border: 1px solid #c7d8e7; border-radius: 14px; background: #f5faff; }
    .newsletter-docx-upload label { display: block; margin-bottom: .7rem; font-weight: 700; color: #102b49; }
    .newsletter-docx-upload input[type="file"] { display: block; width: 100%; margin-bottom: 1.2rem; padding: .85rem; border: 1px solid #a8bfd3; border-radius: 9px; background: #fff; }
    .newsletter-docx-upload button { min-height: 46px; padding: .7rem 1.15rem; border: 0; border-radius: 9px; background: #176ca5; color: #fff; font-weight: 700; cursor: pointer; }
    .newsletter-docx-upload button:hover, .newsletter-docx-upload button:focus-visible { background: #0d527f; }
</style>
<div class="max-w-3xl">
    <a href="{{ cp_route('newsletter-docx.index') }}">All products</a>
    <h1 class="my-4">Import issue for {{ $product->name }}</h1>
    <p class="mb-4">Export the source from Google Docs as Microsoft Word (.docx). Headings, links, text and embedded images become a draft. Review the draft in Statamic before publishing or sending a campaign.</p>
    @foreach($errors->all() as $error)<p role="alert" class="mb-3">{{ $error }}</p>@endforeach
    <form method="post" action="{{ cp_route('newsletter-docx.store', $product) }}" enctype="multipart/form-data" class="newsletter-docx-upload">
        @csrf
        <label for="document">DOCX document (30 MB maximum)</label>
        <input id="document" name="document" type="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
        <button type="submit">Create unpublished draft</button>
    </form>
</div>
@endsection
