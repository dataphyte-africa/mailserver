<?php

namespace Tests\Feature;

use App\Jobs\Tor\QueueTorInvitationReminders;
use App\Mail\TorInvitationMail;
use App\Models\Organisation;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use App\Services\Tor\TorInvitationTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TorInvitationRemindersTest extends TestCase
{
    use RefreshDatabase;

    public function test_individual_resend_dispatches_work_without_sending_in_the_request(): void
    {
        Bus::fake();
        Mail::fake();
        $organisation = Organisation::create(['name' => 'Individual', 'slug' => 'individual', 'status' => 'active']);
        $flow = TorFlow::create(['organisation_id' => $organisation->id, 'title' => 'One', 'content_html' => '<p>Terms.</p>', 'status' => 'active']);
        $invitation = TorInvitation::create(['tor_flow_id' => $flow->id, 'email' => 'one@example.test', 'token' => str_repeat('i', 80), 'status' => 'sent']);
        $this->mock(\App\Services\Platform\CpOperatorScope::class)->shouldReceive('organisationIds')->andReturn([$organisation->id]);
        $request = Request::create('/', 'POST', ['invitation' => $invitation->id]);
        app(\App\Http\Controllers\CP\TorFlowController::class)->send($request, $flow);
        Bus::assertDispatched(QueueTorInvitationReminders::class, fn ($job) => $job->invitationIds === [$invitation->id]);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_bulk_reminders_filter_unsigned_and_process_all_pages_in_batches(): void
    {
        Mail::fake();
        Bus::fake();
        $organisation = Organisation::create(['name' => 'Reminders', 'slug' => 'reminders', 'status' => 'active']);
        $flow = TorFlow::create(['organisation_id' => $organisation->id, 'title' => 'Reminders TOR', 'content_html' => '<p>Terms.</p>', 'status' => 'active']);
        for ($index = 0; $index < 55; $index++) {
            TorInvitation::create(['tor_flow_id' => $flow->id, 'email' => 'signer'.$index.'@example.test', 'expected_name' => 'Signer', 'token' => str_pad((string) $index, 80, 'x'), 'status' => 'sent']);
        }
        $ids = $flow->invitations()->orderBy('id')->pluck('id');
        TorInvitation::whereKey($ids[0])->update(['status' => 'signed', 'signed_at' => now()]);
        TorInvitation::whereKey($ids[1])->update(['status' => 'revoked']);
        TorInvitation::whereKey($ids[2])->update(['status' => 'queued']);
        $filtered = app(TorInvitationTable::class)->data($flow, Request::create('/', 'GET', ['filter' => 'unsigned']));
        $this->assertSame(53, $filtered['invitations']->total());
        $this->assertCount(50, $filtered['invitations']);
        (new QueueTorInvitationReminders($flow->id, $ids->last()))->handle();
        Mail::assertQueued(TorInvitationMail::class, 47);
        Bus::assertDispatched(QueueTorInvitationReminders::class, fn ($job) => $job->afterId === $ids[49]);
        (new QueueTorInvitationReminders($flow->id, $ids->last(), null, $ids[49]))->handle();
        Mail::assertQueued(TorInvitationMail::class, 52);
        $this->assertSame('signed', TorInvitation::find($ids[0])->status);
        $this->assertSame('revoked', TorInvitation::find($ids[1])->status);
        // A repeated batch does not duplicate invitations already queued.
        (new QueueTorInvitationReminders($flow->id, $ids->last()))->handle();
        Mail::assertQueued(TorInvitationMail::class, 52);
        Mail::assertQueued(TorInvitationMail::class, fn ($mail) => $mail->queue === 'emails');
        TorInvitation::whereKey($ids[3])->update(['status' => 'sent', 'sent_at' => now()->addSecond()]);
        (new QueueTorInvitationReminders($flow->id, $ids->last()))->handle();
        Mail::assertQueued(TorInvitationMail::class, 52);
    }

    public function test_selected_ids_are_scoped_to_the_tor_and_closed_tors_are_skipped(): void
    {
        Mail::fake();
        $organisation = Organisation::create(['name' => 'Scope', 'slug' => 'scope', 'status' => 'active']);
        $flow = TorFlow::create(['organisation_id' => $organisation->id, 'title' => 'One', 'content_html' => '<p>Terms.</p>', 'status' => 'active']);
        $other = TorFlow::create(['organisation_id' => $organisation->id, 'title' => 'Other', 'content_html' => '<p>Terms.</p>', 'status' => 'active']);
        $invitation = TorInvitation::create(['tor_flow_id' => $other->id, 'email' => 'other@example.test', 'token' => str_repeat('z', 80)]);
        (new QueueTorInvitationReminders($flow->id, $invitation->id, [$invitation->id]))->handle();
        Mail::assertNothingQueued();
        $other->update(['signing_deadline' => now()->subDay()]);
        (new QueueTorInvitationReminders($other->id, $invitation->id))->handle();
        Mail::assertNothingQueued();
    }
}
