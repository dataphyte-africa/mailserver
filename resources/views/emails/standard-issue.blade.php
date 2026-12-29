@extends('emails.layout', ['footerPartial' => view()->exists($footerPartial ?? '') ? $footerPartial : 'emails.partials.shared.footer-base'])

@section('nameplate')
    <strong style="color:#fff;font-family:Arial,sans-serif">{{ $productName }}</strong>
@endsection

@section('content')
<tr><td class="content-padding" style="padding:24px 32px;font-family:Arial,sans-serif;line-height:1.6">
    @if($heroImageUrl)<img src="{{ $heroImageUrl }}" alt="" width="576" style="width:100%;height:auto">@endif
    <p>{{ $productName }}</p>
    <h1>{{ $entryTitle }}</h1>
    {!! $content !!}
</td></tr>
@endsection
