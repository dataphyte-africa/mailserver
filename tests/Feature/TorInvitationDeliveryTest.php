<?php

namespace Tests\Feature;

use App\Mail\TorInvitationMail;
use App\Models\Organisation;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TorInvitationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_sent_status_is_recorded_only_after_transport_accepts_the_message(): void
    {
        $organisation = Organisation::create(['name' => 'Delivery test', 'slug' => 'delivery-test', 'status' => 'active']);
        $flow = TorFlow::create(['organisation_id' => $organisation->id, 'title' => 'Delivery TOR', 'content_html' => '<p>Terms.</p>', 'status' => 'active']);
        $invitation = TorInvitation::create(['tor_flow_id' => $flow->id, 'email' => 'delivery@example.test', 'expected_name' => 'Test Signer', 'token' => str_repeat('d', 80), 'status' => 'queued']);
        $this->assertNull($invitation->sent_at);
        $this->assertSame('Please sign: Delivery TOR', (new TorInvitationMail($invitation))->envelope()->subject);
        $flow->update(['email_copy' => ['invitation_subject' => 'Confirm your selection as an observer']]);
        $invitation->unsetRelation('flow');
        $this->assertSame('Confirm your selection as an observer', (new TorInvitationMail($invitation))->envelope()->subject);
        $flow->update(['email_copy' => ['invitation_subject' => '   ']]);
        $invitation->unsetRelation('flow');
        $this->assertSame('Please sign: Delivery TOR', (new TorInvitationMail($invitation))->envelope()->subject);
        Mail::mailer('array')->to($invitation->email)->send(new TorInvitationMail($invitation));
        $this->assertSame('sent', $invitation->fresh()->status);
        $this->assertNotNull($invitation->fresh()->sent_at);
        $invitation->update(['status' => 'clicked']);
        Mail::mailer('array')->to($invitation->email)->send(new TorInvitationMail($invitation));
        $this->assertSame('clicked', $invitation->fresh()->status);
    }
}
