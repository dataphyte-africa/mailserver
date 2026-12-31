<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Import issue for {{ $product->name }}</title></head><body><main>
<a href="{{ route('team.product', $product) }}">{{ $product->name }}</a>
<h1>Import DOCX issue</h1>
<p>Export the Google Doc as Microsoft Word (.docx). This creates an unpublished draft with text, links and embedded images. Review it before publishing or sending.</p>
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<form method="post" action="{{ route('team.entry.import.store', $product) }}" enctype="multipart/form-data">@csrf
<label>DOCX document (30 MB maximum) <input name="document" type="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required></label>
<button type="submit">Create unpublished draft</button></form>
</main></body></html>
