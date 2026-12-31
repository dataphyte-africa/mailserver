@extends('statamic::layout')
@section('title', 'Import issue for '.$product->name)
@section('content')
<div class="max-w-3xl">
    <a href="{{ cp_route('newsletter-docx.index') }}">All products</a>
    <h1 class="my-4">Import issue for {{ $product->name }}</h1>
    <p class="mb-4">Export the source from Google Docs as Microsoft Word (.docx). Headings, links, text and embedded images become a draft. Review the draft in Statamic before publishing or sending a campaign.</p>
    @foreach($errors->all() as $error)<p role="alert" class="mb-3">{{ $error }}</p>@endforeach
    <form method="post" action="{{ cp_route('newsletter-docx.store', $product) }}" enctype="multipart/form-data" class="card">
        @csrf
        <label for="document">DOCX document (30 MB maximum)</label>
        <input id="document" name="document" type="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required class="mb-4">
        <button class="btn-primary" type="submit">Create unpublished draft</button>
    </form>
</div>
@endsection
