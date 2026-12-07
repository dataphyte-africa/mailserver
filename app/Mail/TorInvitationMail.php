<?php

namespace App\Mail;

use App\Models\TorInvitation;
use App\Services\Tor\TorPublicUrlService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class TorInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly TorInvitation $invitation) {}

    public function send($mailer)
    {
        $current = $this->invitation->fresh();
        if (! $current || $current->signed_at !== null || in_array($current->status, ['signed', 'revoked'], true)) return null;
        $sent = parent::send($mailer);
        if ($sent) {
            $transactionId = $sent->getSymfonySentMessage()->getOriginalMessage()->getHeaders()
                ->get('X-ElasticEmail-TransactionId')?->getBodyAsString();
            $updates = ['sent_at' => now()];
            if ($transactionId) {
                $updates['elastic_email_transaction_id'] = $transactionId;
            }
            TorInvitation::whereKey($this->invitation->id)->update($updates);
            TorInvitation::whereKey($this->invitation->id)->whereIn('status', ['pending', 'queued', 'sent'])
                ->update(['status' => 'sent']);
        }

        return $sent;
    }

    public function envelope(): Envelope
    {
        $o = $this->invitation->flow->organisation;

        $subject = trim($this->invitation->flow->email_copy['invitation_subject'] ?? '');

        return new Envelope(from: new Address(config('mail.from.address'), $o->default_from_name ?: $o->name), subject: $subject !== '' ? $subject : 'Please sign: '.$this->invitation->flow->title);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.tor.invitation', with: [
            'signingUrl' => app(TorPublicUrlService::class)->signingUrl($this->invitation),
        ]);
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'X-TOR-Invitation-ID' => (string) $this->invitation->id,
            'X-ElasticEmail-Track-Clicks' => 'false',
        ]);
    }
}
