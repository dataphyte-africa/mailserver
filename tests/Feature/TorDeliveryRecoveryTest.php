<?php

namespace Tests\Feature;

use App\Http\Controllers\CP\TorFlowController;
use App\Services\Platform\CpOperatorScope;
use App\Mail\Transport\ElasticEmailTransport;
use App\Jobs\Tor\QueueTorInvitationReminders;
use App\Mail\TorInvitationMail;
use App\Models\Organisation;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\CreatesApplication;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

class TorDeliveryRecoveryTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    private TorInvitation $invitation;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['mail.default' => 'array']);
        $org = Organisation::create(['name' => 'TOR recovery', 'slug' => (string) Str::uuid(), 'status' => 'active']);
        $flow = TorFlow::create([
            'organisation_id' => $org->id, 'title' => 'Terms', 'content_html' => '<p>Original</p>', 'status' => 'active',
            'internal_recipients' => ['office@example.test'],
        ]);
        $this->invitation = $flow->invitations()->create(['email' => 'signer@example.test', 'token' => Str::random(80)]);
    }

    public function test_version_rendered_on_form_is_required_and_old_terms_cannot_be_accepted(): void
    {
        $version = $this->invitation->flow->termsVersion();
        $this->get(route('tor.public.show', $this->invitation->token))->assertOk()->assertSee('name="terms_version" value="'.$version.'"', false);
        $payload = ['agree' => 1, 'full_name' => 'Signer', 'signature_method' => 'type'];
        $this->postJson(route('tor.public.sign', $this->invitation->token), $payload)->assertJsonValidationErrors('terms_version');
        $this->invitation->flow->update(['content_html' => '<p>Revised</p>']);
        $this->postJson(route('tor.public.sign', $this->invitation->token), $payload + ['terms_version' => $version])
            ->assertJsonValidationErrors('terms_version');
        $this->assertNull($this->invitation->fresh()->signed_at);
        $this->assertDatabaseCount('tor_copy_deliveries', 0);
    }

    public function test_signed_pdf_and_recipient_retries_use_the_original_verified_bytes(): void
    {
        $this->freezeTime();
        $this->sign();
        $signed = $this->invitation->fresh();
        $this->assertSame($signed->flow->termsVersion(), $signed->accepted_terms_version);
        $copies = DB::table('tor_copy_deliveries')->where('tor_invitation_id', $signed->id);
        $this->assertSame(2, (clone $copies)->where('status', 'sent')->where('attempts', 1)->count());
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $bytes = Storage::disk('local')->get($signed->signed_pdf_path);
        $this->assertSame($bytes, $messages->first()->getOriginalMessage()->getAttachments()[0]->getBody());
        $url = route('tor.public.download', $signed->token);
        $this->assertSame($bytes, $this->get($url)->assertOk()->streamedContent());

        // Resume a pending organisation copy after an interrupted signing request.
        $office = (clone $copies)->where('copy_type', 'organisation');
        $office->update(['status' => 'pending', 'attempts' => 0, 'available_at' => now()]);
        Storage::disk('local')->put($signed->signed_pdf_path, 'changed');
        $this->get($url)->assertRedirect()->assertSessionHasErrors('download');
        $this->artisan('tor:recover-deliveries')->assertSuccessful();
        $this->assertSame('pending', $office->value('status'));
        $this->artisan('tor:recover-deliveries')->assertSuccessful();
        $this->assertEquals(1, $office->value('attempts'));
        $this->assertCount(2, $messages);

        Storage::disk('local')->put($signed->signed_pdf_path, $bytes);
        $this->travel(5)->minutes();
        $this->artisan('tor:recover-deliveries')->assertSuccessful();
        $this->assertSame('sent', $office->value('status'));
        $this->assertEquals(2, $office->value('attempts'));
        $this->assertCount(3, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->assertSame($signed->getRawOriginal(), $signed->fresh()->getRawOriginal());
    }

    public function test_elastic_email_payload_contains_each_original_verified_signed_pdf(): void
    {
        $this->sign();
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"TransactionID":"mock-1"}'),
            new Response(200, [], '{"TransactionID":"mock-2"}'),
        ]));
        $stack->push(Middleware::history($history));
        $transport = new ElasticEmailTransport('unused-test-key', new Client(['handler' => $stack]));
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        foreach ($messages as $message) {
            $transport->send($message->getOriginalMessage());
        }

        $this->assertCount(2, $history);
        $bytes = Storage::disk('local')->get($this->invitation->fresh()->signed_pdf_path);
        foreach ($history as $index => $request) {
            $payload = json_decode((string) $request['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $files = $payload['Content']['Attachments'];
            $this->assertCount(1, $files);
            $this->assertSame('application/pdf', $files[0]['ContentType']);
            $this->assertSame($messages[$index]->getOriginalMessage()->getAttachments()[0]->getFilename(), $files[0]['Name']);
            $this->assertSame($bytes, base64_decode($files[0]['BinaryContent'], true));
        }
    }

    public function test_missing_pdf_exhausts_attempts_and_unknown_transport_outcome_is_held(): void
    {
        $this->freezeTime();
        $this->sign();
        $signed = $this->invitation->fresh();
        $copies = DB::table('tor_copy_deliveries')->where('tor_invitation_id', $signed->id);
        (clone $copies)->where('copy_type', 'signer')->update(['status' => 'sending', 'updated_at' => now()->subHours(2)]);
        (clone $copies)->where('copy_type', 'organisation')->update(['status' => 'pending', 'attempts' => 2, 'available_at' => now()]);
        Storage::disk('local')->delete($signed->signed_pdf_path);
        $this->artisan('tor:recover-deliveries')->assertSuccessful();
        $this->travel(1)->day();
        $this->artisan('tor:recover-deliveries')->assertSuccessful();
        $this->assertSame('uncertain', (clone $copies)->where('copy_type', 'signer')->value('status'));
        $this->assertSame('failed', (clone $copies)->where('attempts', 3)->value('status'));
        $this->assertCount(2, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_publish_and_exhausted_reminder_failures_release_only_the_matching_claim(): void
    {
        $batch = new QueueTorInvitationReminders($this->invitation->tor_flow_id, $this->invitation->id);
        $manager = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        try {
            $batch->handle();
            $this->fail('Expected publish failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Queue unavailable', $exception->getMessage());
        }
        $this->assertSame('failed', $this->invitation->fresh()->status);
        Mail::swap($manager);
        Mail::fake();
        $batch->handle();
        $queued = Mail::queued(TorInvitationMail::class)->first();
        $this->assertNotNull($queued->reminderClaim);
        $queued->failed(new \RuntimeException('Exhausted'));
        $this->assertSame('failed', $this->invitation->fresh()->status);
        $batch->handle();
        $next = $this->invitation->fresh()->reminder_claim;
        $this->assertNotSame($queued->reminderClaim, $next);
        $queued->failed(new \RuntimeException('Stale worker'));
        $this->assertSame($next, $this->invitation->fresh()->reminder_claim);
    }

    public function test_deadline_is_checked_at_send_and_abandoned_claims_can_be_queued_again(): void
    {
        Mail::fake();
        $batch = new QueueTorInvitationReminders($this->invitation->tor_flow_id, $this->invitation->id);
        $batch->handle();
        $queued = Mail::queued(TorInvitationMail::class)->first();
        $this->invitation->flow->update(['signing_deadline' => now()->subMinute()]);
        $this->assertNull($queued->send(app('mailer')));
        $this->assertSame('failed', $this->invitation->fresh()->status);
        $this->invitation->flow->update(['signing_deadline' => null]);
        $batch->handle();
        $this->travel(25)->hours();
        $this->artisan('tor:recover-deliveries')->assertSuccessful();
        $this->assertSame('failed', $this->invitation->fresh()->status);
        $batch->handle();
        Mail::assertQueued(TorInvitationMail::class, 3);
    }

    public function test_late_delivery_event_cannot_make_a_revoked_invitation_remindable(): void
    {
        $this->invitation->update(['status' => 'revoked', 'elastic_email_transaction_id' => 'test-transaction']);
        $log = new \App\Models\WebhookLog();
        $log->transaction_id = 'test-transaction';
        app(\App\Services\Tor\TorSigningService::class)->applyWebhookEvent($log, 'clicked');
        $this->assertSame('revoked', $this->invitation->fresh()->status);
    }

    public function test_first_invitation_publish_failure_can_be_retried_from_the_access_form(): void
    {
        $this->invitation->update(['status' => 'queued']);
        $queue = \Mockery::mock(\Illuminate\Contracts\Queue\Factory::class);
        $queue->shouldReceive('connection')->andThrow(new \RuntimeException('Publish unavailable'));
        try {
            (new TorInvitationMail($this->invitation))->queue($queue);
            $this->fail('Expected first invitation publish failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Publish unavailable', $exception->getMessage());
        }
        $this->assertSame('failed', $this->invitation->fresh()->status);
        $this->post(route('tor.public.access.request', $this->invitation->flow), ['email' => $this->invitation->email])
            ->assertSessionHas('success');
        $this->assertSame('sent', $this->invitation->fresh()->status);
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public static function resendSelections(): array
    {
        return [['individual'], ['selected'], ['all_unsigned']];
    }

    #[DataProvider('resendSelections')]
    public function test_clicked_invitation_counts_toward_resend_only_after_its_claim_clears(string $selection): void
    {
        Bus::fake();
        Mail::fake();
        $flow = $this->invitation->flow;
        $claim = (string) Str::uuid();
        $this->invitation->forceFill(['status' => 'clicked', 'reminder_claim' => $claim, 'reminder_claimed_at' => now()])->save();
        $this->mock(CpOperatorScope::class)->shouldReceive('organisationIds')->andReturn([$flow->organisation_id]);
        $controller = app(TorFlowController::class);
        $resend = fn () => $selection === 'individual'
            ? $controller->send(Request::create('/', 'POST', ['invitation' => $this->invitation->id]), $flow)
            : $controller->bulkResend(Request::create('/', 'POST', ['selection' => $selection, 'invitations' => [$this->invitation->id]]), $flow);

        $resend();
        $this->assertStringStartsWith('0 ', session('success'));
        Bus::assertNotDispatched(QueueTorInvitationReminders::class);
        $this->assertSame($claim, $this->invitation->fresh()->reminder_claim);

        $this->invitation->forceFill(['reminder_claim' => null, 'reminder_claimed_at' => null])->save();
        $resend();
        $this->assertStringStartsWith('1 ', session('success'));
        Bus::assertDispatchedTimes(QueueTorInvitationReminders::class, 1);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    private function sign(): void
    {
        $this->post(route('tor.public.sign', $this->invitation->token), [
            'terms_version' => $this->invitation->flow->termsVersion(), 'agree' => 1, 'full_name' => 'Signer', 'signature_method' => 'type',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }
}
