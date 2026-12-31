@extends('statamic::layout')
@section('title', 'Import newsletter issue')
@section('content')
<div class="max-w-3xl">
    <h1 class="mb-4">Import newsletter issue</h1>
    <p class="mb-6">Export your Google Doc as Microsoft Word (.docx), then choose its product. Import creates an unpublished draft and never sends an email.</p>
    @forelse($products as $product)
        <div class="card mb-3"><strong>{{ $product->organisation->name }}</strong> · {{ $product->name }}
            <a class="btn ml-3" href="{{ cp_route('newsletter-docx.form', $product) }}">Import DOCX</a>
        </div>
    @empty
        <p>No standard newsletter products are available.</p>
    @endforelse
</div>
@endsection
