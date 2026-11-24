@component('emails.tor.layout', ['organisation' => $invitation->flow->organisation])
    @php($customCopy = $invitation->flow->email_copy['invitation'] ?? null)
    @if($customCopy)
        <div style="margin:0 0 22px;">{!! app(\App\Services\Tor\TorInvitationCopyRenderer::class)->render($invitation, $customCopy) !!}</div>
    @else
        <p style="margin:0 0 18px;">Dear {{ $invitation->expected_name ?: 'Signer' }},</p>
        <p style="margin:0 0 22px;">{{ $invitation->flow->organisation->name }} has invited you to read and sign <strong>{{ $invitation->flow->title }}</strong>.</p>
    @endif
    <p style="margin:0 0 22px;"><a href="{{ $signingUrl }}" style="display:inline-block;padding:12px 20px;background:#183a70;border-radius:6px;color:#ffffff;text-decoration:none;font-weight:bold;">Read and sign the TOR</a></p>
    <p style="margin:0 0 12px;color:#52627b;font-size:14px;line-height:1.5;">If the signing button above is not clickable, copy and paste this link into your browser:<br><a href="{{ $signingUrl }}" style="color:#183a70;word-break:break-word;">{{ $signingUrl }}</a></p>
    @foreach(app(\App\Services\Tor\TorInvitationCopyRenderer::class)->linkFallbacks($invitation) as $link)
        <p style="margin:0 0 12px;color:#52627b;font-size:14px;line-height:1.5;">If the {{ $link['label'] }} link above is not clickable, copy and paste this link into your browser:<br><a href="{{ $link['url'] }}" style="color:#183a70;word-break:break-word;">{{ $link['url'] }}</a></p>
    @endforeach
    <p style="margin:0;color:#52627b;font-size:14px;">This personal link remains available until you complete signing or it is revoked.</p>
@endcomponent
