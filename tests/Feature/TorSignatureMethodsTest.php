<?php

namespace Tests\Feature;

use App\Models\Organisation;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\TestCase;
use Tests\CreatesApplication;

class TorSignatureMethodsTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    public function test_per_tor_methods_control_the_form_and_server_validation(): void
    {
        Mail::fake();
        Storage::fake('local');
        $organisation = Organisation::create(['name' => 'Signature test', 'slug' => 'signature-test', 'status' => 'active']);
        $flow = TorFlow::create(['organisation_id' => $organisation->id, 'title' => 'Signature TOR', 'status' => 'active', 'content_html' => '<p>Terms.</p>']);
        $this->assertSame(['snap', 'draw', 'type'], $flow->allowedSignatureMethods());
        $flow->signature_methods = ['type'];
        $flow->save();
        $this->assertSame(['type'], $flow->fresh()->allowedSignatureMethods());
        $invitation = TorInvitation::create(['tor_flow_id' => $flow->id, 'expected_name' => 'Test Signer', 'email' => 'signature@example.test', 'token' => str_repeat('m', 80)]);
        $this->get(route('tor.public.show', $invitation->token))->assertOk()
            ->assertSee('value="type"', false)->assertDontSee('value="snap"', false)->assertDontSee('value="draw"', false);
        $this->post(route('tor.public.sign', $invitation->token), ['terms_version' => $invitation->flow->termsVersion(), 'agree' => '1', 'full_name' => 'Test Signer', 'signature_method' => 'draw'])
            ->assertSessionHasErrors('signature_method');
        $this->assertNull($invitation->fresh()->signed_at);
        $this->post(route('tor.public.sign', $invitation->token), ['terms_version' => $invitation->flow->termsVersion(), 'agree' => '1', 'full_name' => 'Test Signer', 'signature_method' => 'type'])
            ->assertSessionHasNoErrors();
        $this->assertSame('signed', $invitation->fresh()->status);
    }
}
