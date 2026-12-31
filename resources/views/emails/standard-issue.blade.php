@extends('emails.layout', [
    'footerPartial' => view()->exists($footerPartial ?? '') ? $footerPartial : 'emails.partials.shared.footer-base',
    'hideCollectionHeader' => !empty($heroImageUrl),
])

@section('nameplate')
    <strong style="color:#fff;font-family:Arial,sans-serif">{{ $productName }}</strong>
@endsection

@section('content')
@if($heroImageUrl)
<tr><td style="padding:0;">
    <img src="{{ $heroImageUrl }}" alt="{{ $productName }}" width="640" style="display:block;width:100%;max-width:640px;height:auto;border:0;">
</td></tr>
@endif
<tr><td class="content-padding" style="padding:24px 32px;font-family:Arial,sans-serif;line-height:1.6">
    @unless($heroImageUrl)
    <h1>{{ $entryTitle }}</h1>
    @endunless
    {!! $content !!}
</td></tr>
@endsection
