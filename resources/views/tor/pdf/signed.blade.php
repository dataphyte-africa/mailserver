@php($organisation = $invitation->flow->organisation)
<!doctype html>
<html><head><meta charset="utf-8"><style>
@page{margin:106px 45px 96px}
body{font-family:DejaVu Sans;font-size:9.5pt;line-height:1.32;color:#111}
.pdf-header{position:fixed;top:-82px;left:0;right:0;height:48px;border-bottom:1px solid #d6dbe3;color:#404d61}.pdf-header-brand{float:left;width:180px;height:38px;line-height:38px;font-size:13pt}.pdf-header-logo{display:block;max-width:132px;max-height:31px;width:auto;height:auto}.pdf-header-address{float:right;width:220px;padding-top:1px;text-align:right;font-size:8.5pt;line-height:1.35}
article p{margin:0 0 7px}article h2{font-size:14.5pt;line-height:1.16;margin:14px 0 6px;page-break-after:avoid}article h3{font-size:11.5pt;line-height:1.18;margin:12px 0 5px;page-break-after:avoid}article ul,article ol{margin:0 0 8px;padding-left:23px}article li{margin:0 0 4px;padding-left:1px}article li p{margin:0}article li:last-child{margin-bottom:0}
.footer{position:fixed;bottom:-78px;left:0;right:0;font-size:8pt;color:#555;border-top:1px solid #ccc;padding-top:6px}.footer .page:after{content:counter(page)}
.audit-footer{position:fixed;bottom:-35px;left:0;right:0;font-size:8pt;line-height:1.4;color:#555;font-weight:normal}.bank-details{page-break-inside:avoid;margin:14px 0}.bank-details p{margin:3px 0}
.certificate-page-break{page-break-after:always}.certificate{border:1px solid #ddd;padding:28px}.certificate h1{font-size:16pt;letter-spacing:.02em;margin:0 0 18px}.signature{max-height:95px;max-width:260px}
</style></head><body>
<header class="pdf-header"><div class="pdf-header-brand">@if($headerLogoDataUri)<img class="pdf-header-logo" src="{{ $headerLogoDataUri }}" alt="{{ $organisation->name }}">@else{{ $organisation->name }}@endif</div><div class="pdf-header-address">{{ $headerAddress }}</div></header>
<div class="footer">{{ $invitation->flow->title }} <span style="float:right">Page <span class="page"></span></span></div>
<div class="audit-footer">Signed from IP address {{ $invitation->ip_address ?? 'not recorded' }}.
@if($invitation->latitude !== null && $invitation->longitude !== null)
Location: {{ $invitation->latitude }}, {{ $invitation->longitude }}@if($invitation->location_accuracy !== null) (accuracy ±{{ $invitation->location_accuracy }} m)@endif.
@if($invitation->location_captured_at) Location captured on {{ $invitation->location_captured_at->format('d M Y, H:i T') }}.@endif
@endif
</div>
<article>{!! $invitation->flow->content_html !!}</article>
<div class="certificate-page-break"></div>
<section class="certificate"><h1>Acknowledgement</h1><p>I, <strong>{{ $invitation->signer_name }}</strong>, confirm that I have read and agreed to all terms listed in <strong>{{ $invitation->flow->title }}</strong>.</p><p><strong>Signer name:</strong> {{ $invitation->signer_name }}<br><strong>Email:</strong> {{ $invitation->email }}<br><strong>Signed:</strong> {{ $invitation->signed_at?->format('d M Y, H:i T') }}<br><strong>Verification code:</strong> {{ $invitation->verification_code }}</p>
@foreach($invitation->flow->signerSections() as $section)
@if(collect($section['fields'])->contains(fn ($field) => ! in_array($field['type'], ['passport_photo', 'bank_account'], true)))<h3>{{ $section['heading'] }}</h3>@endif
@foreach($section['fields'] as $field)
@php($value = ($invitation->signer_field_values ?? [])[$field['handle']] ?? null)
@if($field['type'] === 'passport_photo')
<div style="page-break-inside:avoid;margin:14px 0"><h3>Passport</h3>@if(filled($passportImages[$field['handle']] ?? null))<img src="{{ $passportImages[$field['handle']] }}" alt="Passport" style="width:132px;height:132px;border:1px solid #ddd">@else<p>—</p>@endif</div>
@elseif($field['type'] === 'bank_account')
<div class="bank-details"><h3>Bank account Details</h3><p><strong>Bank:</strong> {{ is_array($value) ? ($value['bank_name'] ?? '—') : '—' }}</p><p><strong>Account Number:</strong> {{ is_array($value) ? ($value['account_number'] ?? '—') : '—' }}</p><p><strong>Account Name:</strong> {{ is_array($value) ? ($value['account_name'] ?? '—') : '—' }}</p></div>
@else
<p><strong>{{ $field['label'] }}:</strong> @if(is_array($value)){{ collect(['Bank' => $value['bank_name'] ?? null, 'Account number' => $value['account_number'] ?? null, 'Account name' => $value['account_name'] ?? null])->filter()->map(fn ($item, $label) => $label.': '.$item)->implode(' · ') ?: '—' }}@elseif($field['type'] === 'checkbox'){{ $value ? 'Yes' : 'No' }}@else{{ $value ?? '—' }}@endif</p>
@endif
@endforeach
@endforeach
<p><strong>Signature</strong></p>@if($invitation->signature_method === 'snap')<img class="signature" src="{{ storage_path('app/private/'.$invitation->signature_data) }}">@elseif($invitation->signature_method === 'draw')<img class="signature" src="{{ $invitation->signature_data }}">@else<p style="font-family:cursive;font-size:24pt">{{ $invitation->signer_name }}</p>@endif</section>
</body></html>
