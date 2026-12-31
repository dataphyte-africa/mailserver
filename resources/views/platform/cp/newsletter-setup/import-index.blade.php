@extends('statamic::layout')
@section('title', 'Import newsletter issue')
@section('content')
<style>
    .newsletter-docx-card { display: flex; align-items: center; justify-content: space-between; gap: 1.5rem; padding: 1.5rem; border: 1px solid #c7d8e7; border-radius: 14px; background: #f5faff; }
    .newsletter-docx-card h2 { margin: .35rem 0 0; font-size: 1.25rem; font-weight: 700; color: #102b49; }
    .newsletter-docx-card p { margin: 0; color: #52677e; }
    .newsletter-docx-action { display: inline-flex; flex: none; align-items: center; justify-content: center; gap: .6rem; min-height: 46px; padding: .7rem 1.15rem; border-radius: 9px; background: #176ca5; color: #fff !important; font-weight: 700; text-decoration: none !important; }
    .newsletter-docx-action:hover, .newsletter-docx-action:focus-visible { background: #0d527f; }
    .newsletter-docx-action:focus-visible { outline: 3px solid #7dc9f3; outline-offset: 3px; }
    @media (max-width: 640px) { .newsletter-docx-card { align-items: stretch; flex-direction: column; } }
</style>
<div class="max-w-3xl">
    <h1 class="mb-4">Import newsletter issue</h1>
    <p class="mb-6">Export your Google Doc as Microsoft Word (.docx), then choose its product. Import creates an unpublished draft and never sends an email.</p>
    @forelse($products as $product)
        <div class="newsletter-docx-card mb-3">
            <div>
                <p>{{ $product->organisation->name }}</p>
                <h2>{{ $product->name }}</h2>
            </div>
            <a class="newsletter-docx-action" href="{{ cp_route('newsletter-docx.form', $product) }}">Choose DOCX <span aria-hidden="true">&rarr;</span></a>
        </div>
    @empty
        <p>No standard newsletter products are available.</p>
    @endforelse
</div>
@endsection
