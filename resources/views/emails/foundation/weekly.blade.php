@extends('emails.layout')

@php
    $hideCollectionHeader = true;
    $hideArchiveLinks = true;
@endphp

@section('nameplate')
    <span style="font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;
                 font-size:10px;font-weight:700;letter-spacing:3px;
                 text-transform:uppercase;color:rgba(255,255,255,0.55);">
    </span>
@endsection

@section('content')
    @php
        $brandColor = $headerColor ?? ($newsletterSettings['foundation_brand_color'] ?? '#1b4332');
        $displayDate = $sentDate ?? now()->format('F j, Y');
        $weeklyContent = app(\App\Services\Newsletter\FoundationEmailContentFormatter::class)->format($content ?? '');
        $weeklyContent = preg_replace(
            '/<h[1-6]\b[^>]*>(\s*(?:<[^>]+>\s*)*Dear\b.*?)<\/h[1-6]>/is',
            '<p style="margin:0 0 18px;font-family:Helvetica,Arial,sans-serif;font-size:18px;font-weight:700;line-height:1.5;color:#172033;">$1</p>',
            $weeklyContent,
        );

        try {
            $displayDate = \Illuminate\Support\Carbon::parse($displayDate)->format('l, F j, Y');
        } catch (\Throwable $e) {
            // Keep the provided value if it cannot be parsed.
        }
    @endphp

    {{-- Hero image --}}
    @if(!empty($heroImageUrl))
    <tr>
        <td class="hero-image" style="padding:0;">
            @if(!empty($heroImageLinkUrl))<a href="{{ $heroImageLinkUrl }}">@endif
            <img src="{{ $heroImageUrl }}"
                 alt="{{ $subject }}"
                 width="600"
                 style="width:100%;height:auto;display:block;">
            @if(!empty($heroImageLinkUrl))</a>@endif
        </td>
    </tr>
    @endif

    {{-- Date --}}
    <tr>
        <td class="content-padding"
            style="padding:20px 40px 0;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;
                   font-size:13px;line-height:1.5;color:#7b8794;">
            {{ $displayDate }}
        </td>
    </tr>


    {{-- Body --}}
    <tr>
        <td class="content-padding"
            style="padding:24px 40px;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;
                   font-size:15px;line-height:1.75;color:#333333;">
            {!! $weeklyContent !!}
        </td>
    </tr>

    {{-- CTA --}}
    <tr>
        <td style="padding:0 40px 40px;text-align:center;">
            <a href="{{ $ctaUrl ?? 'https://dataphyte.org' }}" target="_blank" rel="noopener noreferrer"
               style="display:inline-block;background-color:{{ $brandColor }};color:#ffffff;
                      font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;font-size:14px;
                      font-weight:600;text-decoration:none;padding:12px 28px;border-radius:3px;">
                {{ $ctaText ?? 'Visit Dataphyte Foundation' }} &rarr;
            </a>
        </td>
    </tr>

@endsection
