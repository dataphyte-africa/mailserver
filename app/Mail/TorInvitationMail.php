<?php

namespace App\Mail;

use App\Models\TorInvitation;
use App\Services\Tor\TorPublicUrlService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class TorInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [60, 300];

    // Older serialized invitation messages have no reminder claim.
    public ?string $reminderClaim = null;

    public function __construct(public readonly TorInvitation $invitation, ?string $reminderClaim = null)
    {
        $this->reminderClaim = $reminderClaim;
    }

    public function queue(QueueFactory $queue)
    {
        try {
            return parent::queue($queue);
        } catch (\Throwable $exception) {
            $this->releaseReminder();
            throw $exception;
        }
    }

    public function send($mailer)
    {
        $current = $this->invitation->fresh('flow');
        if (! $current || $current->signed_at !== null || in_array($current->status, ['signed', 'revoked'], true)) return null;
        if ($current->reminder_claim !== $this->reminderClaim) {
            return null;
        }
        if (! $current->flow->canInviteSigners()) {
            $this->releaseReminder();
            return null;
        }
        $sent = parent::send($mailer);
        if ($sent) {
            $transactionId = $sent->getSymfonySentMessage()->getOriginalMessage()->getHeaders()
                ->get('X-ElasticEmail-TransactionId')?->getBodyAsString();
            $updates = ['sent_at' => now()];
            if ($transactionId) {
                $updates['elastic_email_transaction_id'] = $transactionId;
            }
            $eligible = TorInvitation::whereKey($current->id)->whereNull('signed_at')->whereNotIn('status', ['signed', 'revoked']);
            $eligible->where('reminder_claim', $this->reminderClaim);
            (clone $eligible)->update($updates);
            (clone $eligible)->whereIn('status', ['pending', 'queued', 'sent', 'failed', 'bounced'])->update(['status' => 'sent']);
        }
        $this->releaseReminder();

        return $sent;
    }

    public function failed(\Throwable $exception): void
    {
        $this->releaseReminder();
    }

    private function releaseReminder(): void
    {
        $claim = TorInvitation::whereKey($this->invitation->id)->where('tor_flow_id', $this->invitation->tor_flow_id)
            ->where('reminder_claim', $this->reminderClaim)->whereNull('signed_at');
        (clone $claim)->where('status', 'queued')->update(['status' => 'failed', 'reminder_claim' => null, 'reminder_claimed_at' => null]);
        if ($this->reminderClaim === null) {
            return;
        }
        $claim->whereNotIn('status', ['signed', 'revoked'])->update(['reminder_claim' => null, 'reminder_claimed_at' => null]);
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
