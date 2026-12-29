<?php

namespace Tests\Feature;

use App\Mail\TorCompletedMail;
use App\Models\Organisation;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use App\Services\Tor\GoogleDriveOrganisationUploadStorage;
use App\Services\Tor\TorPdfService;
use App\Services\Tor\TorSigningService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\CreatesApplication;

class TorSigningAcceptanceTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    private TorInvitation $invitation;

    private TorFlow $flow;

    private MockInterface $drive;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $organisation = Organisation::create(['name' => 'TOR test', 'slug' => (string) Str::uuid(), 'status' => 'active']);
        $this->flow = TorFlow::create([
            'organisation_id' => $organisation->id, 'title' => 'Terms', 'content_html' => '<p>Terms</p>', 'status' => 'active',
            'signer_fields' => [['type' => 'passport_photo', 'handle' => 'photo', 'label' => 'Photo']],
        ]);
        $this->flow->refresh();
        $this->invitation = $this->flow->invitations()->create(['email' => 'signer@example.test', 'token' => Str::random(80)]);
        $this->drive = $this->mock(GoogleDriveOrganisationUploadStorage::class);
    }

    public static function ineligible(): array
    {
        return [
            'closed' => [['status' => 'closed'], [], 403],
            'past deadline' => [['signing_deadline' => '2000-01-01'], [], 403],
            'before opening' => [['signing_opens_at' => 'tomorrow'], [], 403],
            'revoked' => [[], ['status' => 'revoked'], 403],
            'signed' => [[], ['status' => 'signed'], 422],
            'signed with stale delivery status' => [[], ['status' => 'clicked', 'signed_at' => '2020-01-01'], 422],
        ];
    }

    #[DataProvider('ineligible')]
    public function test_ineligible_post_stops_before_upload(array $flow, array $invitation, int $status): void
    {
        $this->flow->update($flow);
        $this->invitation->update($invitation);
        $before = $this->invitation->fresh()->getRawOriginal();
        $this->drive->shouldNotReceive('uploadTorPassportPhoto');
        $this->postJson($this->signUrl(), $this->payloadWithPhoto())->assertStatus($status);
        $this->assertSame($before, $this->invitation->fresh()->getRawOriginal());
        Mail::assertNothingSent();
    }

    public function test_method_disabled_during_upload_rejects_acceptance_and_cleans_up(): void
    {
        $this->duringUpload(function () {
            $this->flow->signature_methods = ['draw'];
            $this->flow->save();
        });
        $this->postJson($this->signUrl(), $this->payloadWithPhoto())->assertUnprocessable()->assertJsonValidationErrors('signature_method');
        $this->assertNull($this->invitation->fresh()->signed_at);
        Mail::assertNothingSent();
    }

    public function test_terms_edited_during_upload_require_new_acceptance(): void
    {
        $this->duringUpload(fn () => $this->flow->update(['content_html' => '<p>New terms</p>']));
        $this->postJson($this->signUrl(), $this->payloadWithPhoto())->assertUnprocessable()->assertJsonValidationErrors('terms_version');
        $this->assertNull($this->invitation->fresh()->accepted_terms_version);
        Mail::assertNothingSent();
    }

    public function test_deadline_passing_during_upload_rejects_acceptance(): void
    {
        $this->freezeTime();
        $this->flow->update(['signing_deadline' => now()->addMinute()]);
        $this->duringUpload(fn () => $this->travel(2)->minutes());

        $this->postJson($this->signUrl(), $this->payloadWithPhoto())->assertForbidden();
        $this->assertNull($this->invitation->fresh()->signed_at);
        Mail::assertNothingSent();
    }

    public function test_snap_signature_keeps_its_local_image_and_signed_pdf(): void
    {
        $image = UploadedFile::fake()->image('signature.jpg');
        $this->post($this->signUrl(), [
            'terms_version' => $this->flow->termsVersion(), 'agree' => 1, 'full_name' => 'Signer', 'signature_method' => 'snap', 'signature_upload' => $image,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $signed = $this->invitation->fresh();
        $this->assertSame('snap', $signed->signature_method);
        $this->assertSame($image->getContent(), Storage::disk('local')->get($signed->signature_data));
        Storage::disk('local')->assertExists($signed->signed_pdf_path);
    }

    public function test_overlapping_submission_keeps_only_the_winning_signature_and_pdf(): void
    {
        $this->mock(TorPdfService::class)->shouldReceive('generate')->once()->andReturnUsing(function () {
            Storage::disk('local')->put('signed.pdf', 'winning PDF');
            return 'signed.pdf';
        });
        $winner = null;
        $this->duringUpload(function () use (&$winner) {
            $winner = app(TorSigningService::class)->complete($this->invitation, [
                'terms_version' => $this->flow->termsVersion(), 'full_name' => 'First signer', 'signature_method' => 'type',
            ], null, '127.0.0.1')->getRawOriginal();
        });

        $this->postJson($this->signUrl(), $this->payloadWithPhoto())->assertUnprocessable();
        $this->assertSame($winner, $this->invitation->fresh()->getRawOriginal());
        $this->assertSame('First signer', $winner['signature_data']);
        Mail::assertSent(TorCompletedMail::class, 1);
    }

    public function test_invalid_drawings_are_rejected_before_upload_and_valid_png_is_preserved(): void
    {
        $this->drive->shouldNotReceive('uploadTorPassportPhoto');
        $prefix = 'data:image/png;base64,';
        $png = UploadedFile::fake()->image('signature.png', 600, 160)->getContent();
        $invalid = [
            '', $prefix.'***', $prefix.base64_encode('plain text'),
            $prefix.base64_encode(UploadedFile::fake()->image('wrong.jpg')->getContent()),
            $prefix.base64_encode(substr($png, 0, 35).substr($png, -12)),
            $prefix.base64_encode(UploadedFile::fake()->image('wide.png', 4097, 8)->getContent()),
            $prefix.base64_encode(UploadedFile::fake()->image('large.png', 2500, 2000)->getContent()),
            $prefix.str_repeat('A', 200000),
        ];
        foreach ($invalid as $value) {
            $payload = array_merge($this->payloadWithPhoto(), ['signature_method' => 'draw', 'signature_drawn' => $value]);
            $this->postJson($this->signUrl(), $payload)->assertUnprocessable()->assertJsonValidationErrors('signature_drawn');
        }
        Mail::assertNothingSent();
        $valid = $prefix.base64_encode($png);
        $this->post($this->signUrl(), ['terms_version' => $this->flow->termsVersion(), 'agree' => 1, 'full_name' => 'Signer', 'signature_method' => 'draw', 'signature_drawn' => $valid])
            ->assertRedirect()->assertSessionHasNoErrors();
        $signed = $this->invitation->fresh();
        $this->assertSame($valid, $signed->signature_data);
        Storage::disk('local')->assertExists($signed->signed_pdf_path);
    }

    private function signUrl(): string
    {
        return route('tor.public.sign', $this->invitation->token);
    }

    private function payloadWithPhoto(): array
    {
        return [
            'terms_version' => $this->flow->termsVersion(), 'agree' => 1, 'full_name' => 'Second signer', 'signature_method' => 'type',
            'signer_fields' => ['photo' => UploadedFile::fake()->image('photo.jpg')],
            'signer_field_quality' => ['photo' => 'passed'],
        ];
    }

    private function duringUpload(callable $callback): void
    {
        $this->drive->shouldReceive('uploadTorPassportPhoto')->once()->andReturnUsing(function () use ($callback) {
            $callback();
            return ['id' => 'photo-id', 'url' => 'https://example.test/photo', 'filename' => 'photo.jpg'];
        });
        $this->drive->shouldReceive('delete')->once()->with('photo-id');
    }
}
