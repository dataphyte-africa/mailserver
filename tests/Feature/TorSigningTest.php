<?php

namespace Tests\Feature;

use App\Mail\TorCompletedMail;
use App\Mail\TorInvitationMail;
use App\Mail\TorSignerRegisterMail;
use App\Jobs\Tor\ProcessTorSignerCsvImport;
use App\Models\Organisation;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use App\Services\Tor\TorSignerRegisterService;
use App\Services\Tor\TorPublicUrlService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Foundation\Testing\TestCase;
use Tests\CreatesApplication;

class TorSigningTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    public function test_signer_csv_import_is_processed_by_a_worker_batch(): void
    {
        Storage::fake('local');
        Mail::fake();
        $organisation = Organisation::query()->create([
            'name' => 'Dataphyte Foundation',
            'slug' => 'dataphyte-foundation',
            'status' => 'active',
        ]);
        $flow = TorFlow::query()->create([
            'organisation_id' => $organisation->id,
            'title' => 'Queued import TOR',
            'content_html' => '<p>Terms.</p>',
            'invitation_columns' => [
                ['handle' => 'gender', 'label' => 'Gender', 'type' => 'text', 'required' => true],
                ['handle' => 'group_link', 'label' => 'Group Link', 'type' => 'text', 'required' => true],
            ],
            'email_copy' => ['invitation' => '<p>Dear <strong>[fullname]</strong>, [organisation_name] selected you for [tor_title] as [gender].</p><p>Join the group: [group_link]. [tor_link]</p>'],
            'status' => 'active',
        ]);
        $path = 'tor-signer-imports/queued.csv';
        $csv = "full_name,email,state,position,phone_number,gender,group_link\nQueued Signer,queued@example.test,Lagos,Coordinator,08000000000,male,https://chat.example.test/group\n";
        Storage::disk('local')->put($path, $csv);
        $importId = 'queued-import';
        Cache::put(ProcessTorSignerCsvImport::cacheKey($importId), [
            'status' => 'queued',
            'processed' => 0,
            'imported' => 0,
            'invitations_queued' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ], now()->addDay());

        (new ProcessTorSignerCsvImport(
            $flow->id,
            $importId,
            $path,
            ['full_name', 'email', 'state', 'position', 'phone_number', 'gender', 'group_link'],
            strlen("full_name,email,state,position,phone_number,gender,group_link\n"),
        ))->handle();

        $this->assertDatabaseHas('tor_invitations', [
            'tor_flow_id' => $flow->id,
            'email' => 'queued@example.test',
            'expected_name' => 'Queued Signer',
            'status' => 'queued',
            'sent_at' => null,
        ]);
        Mail::assertQueued(TorInvitationMail::class, 1);
        $invitation = TorInvitation::query()->where('email', 'queued@example.test')->firstOrFail();
        $this->assertSame(['gender' => 'male', 'group_link' => 'https://chat.example.test/group'], $invitation->invitation_values);
        $rendered = (new TorInvitationMail($invitation->load('flow.organisation')))->render();
        $this->assertStringContainsString('Dataphyte Foundation selected you for Queued import TOR as male.', $rendered);
        $this->assertStringContainsString('<strong>Queued Signer</strong>', $rendered);
        $this->assertStringContainsString('href="https://chat.example.test/group"', $rendered);
        $this->assertStringContainsString('Read and sign the ToR', $rendered);
        $this->assertStringContainsString('href="https://chat.example.test/group"', $rendered);
        $this->assertStringContainsString('If the signing button above is not clickable', $rendered);
        $this->assertStringContainsString('If the Group Link link above is not clickable', $rendered);
        $register = app(TorSignerRegisterService::class)->csv($flow);
        $this->assertSame(['Gender', 'Group Link'], array_slice(str_getcsv(strtok($register, "\n")), 2, 2));
        Storage::disk('local')->assertMissing($path);
        $this->assertSame('complete', Cache::get(ProcessTorSignerCsvImport::cacheKey($importId))['status']);
    }

    public function test_personal_link_clicks_and_signs_without_expiring(): void
    {
        Storage::fake('local');
        Mail::fake();
        $organisation = Organisation::query()->create([
            'name' => 'Dataphyte Foundation',
            'slug' => 'dataphyte-foundation',
            'status' => 'active',
            'addresses' => [['label' => 'Main office', 'address' => '1 Example Road, Abuja']],
            'social_links' => ['linkedin' => 'https://linkedin.example.test/dataphyte'],
        ]);
        $flow = TorFlow::query()->create([
            'organisation_id' => $organisation->id,
            'title' => 'Observer TOR',
            'content_html' => '<p>Terms of reference.</p>',
            'internal_recipients' => ['internal@example.test'],
            'signer_fields' => [[
                'type' => 'section',
                'heading' => 'Bank details',
                'instructions' => 'Provide the account that should receive payment.',
                'fields' => [
                    ['handle' => 'bank_name_ab123', 'label' => 'Bank Name', 'help' => '', 'type' => 'text', 'required' => true],
                    ['handle' => 'agreement_cd456', 'label' => 'I confirm these details are accurate.', 'help' => '', 'type' => 'checkbox', 'required' => true],
                ],
            ]],
            'collect_signer_location' => true,
            'require_signer_location' => true,
            'status' => 'active',
        ]);
        $invitation = TorInvitation::query()->create(['tor_flow_id' => $flow->id, 'expected_name' => 'Ada Example', 'state' => 'Lagos', 'position' => 'Coordinator', 'phone_number' => '08000000000', 'email' => 'signer@example.test', 'token' => str_repeat('a', 80)]);

        $this->get(route('tor.public.show', $invitation->token))->assertOk()->assertSee('Observer TOR');
        $this->assertDatabaseHas('tor_invitations', ['id' => $invitation->id, 'status' => 'clicked']);
        $this->get(route('tor.public.download', $invitation->token))
            ->assertRedirect(route('tor.public.show', $invitation->token))
            ->assertSessionHasErrors('download');

        $this->post(route('tor.public.sign', $invitation->token), [
            'terms_version' => $invitation->flow->termsVersion(),
            'agree' => '1', 'full_name' => 'Ada Example', 'signature_method' => 'type',
            'location_consent' => '1', 'location_latitude' => '9.0765000', 'location_longitude' => '7.3986000', 'location_accuracy' => '12',
            'signer_fields' => ['bank_name_ab123' => 'Example Bank', 'agreement_cd456' => '1'],
        ])->assertRedirect(route('tor.public.show', $invitation->token));

        $fresh = $invitation->fresh();
        $this->assertSame('signed', $fresh->status);
        $this->assertNotEmpty($fresh->verification_code);
        $this->assertNotEmpty($fresh->document_hash);
        $this->assertSame('Example Bank', $fresh->signer_field_values['bank_name_ab123']);
        $this->assertSame('9.0765000', $fresh->latitude);
        $this->assertSame('7.3986000', $fresh->longitude);
        $this->assertSame('12.00', $fresh->location_accuracy);
        Storage::disk('local')->assertExists($fresh->signed_pdf_path);
        $this->get(route('tor.public.download', $invitation->token))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=ada-example-signed-tor-dataphyte-foundation.pdf');
        Mail::assertSent(TorCompletedMail::class, 2);
        Mail::assertSent(TorCompletedMail::class, fn (TorCompletedMail $mail): bool => $mail->copyType === 'signer');
        Mail::assertSent(TorCompletedMail::class, fn (TorCompletedMail $mail): bool => $mail->copyType === 'organisation');
        $this->assertStringContainsString('Dear Ada Example', (new TorInvitationMail($fresh->load('flow.organisation')))->render());
        $this->assertSame('false', (new TorInvitationMail($fresh->load('flow.organisation')))->headers()->text['X-ElasticEmail-Track-Clicks']);
        $this->assertStringContainsString('Download your original signed copy', (new TorCompletedMail($fresh->load('flow.organisation'), 'signer'))->render());
        $this->assertStringContainsString('Download the organisation copy', (new TorCompletedMail($fresh->load('flow.organisation'), 'organisation'))->render());
        $csv = app(TorSignerRegisterService::class)->csv($flow->fresh());
        $headers = str_getcsv(strtok($csv, "\n"));
        $this->assertSame(['Bank Name', 'I confirm these details are accurate.'], array_slice($headers, 5, 2));
        $this->assertStringContainsString('Lagos,Coordinator,08000000000,signer@example.test', $csv);
        $this->assertStringContainsString('"Example Bank",Yes,signed', $csv);
        $this->assertStringContainsString(route('tor.public.download', $invitation->token), $csv);
        $this->assertStringContainsString('Log in to download the signer register', (new TorSignerRegisterMail($flow->fresh('organisation'), false, 1))->render());
        $this->get(route('tor.public.show', $invitation->token))
            ->assertOk()
            ->assertSee('Download your signed TOR PDF')
            ->assertDontSee('Complete signing');

        $missingPdfInvitation = TorInvitation::query()->create([
            'tor_flow_id' => $flow->id,
            'expected_name' => 'Missing PDF Example',
            'email' => 'missing-pdf@example.test',
            'token' => str_repeat('c', 80),
            'status' => 'signed',
            'signed_pdf_path' => 'tor-signed/missing.pdf',
        ]);
        $this->get(route('tor.public.download', $missingPdfInvitation->token))
            ->assertRedirect(route('tor.public.show', $missingPdfInvitation->token))
            ->assertSessionHasErrors('download');

        $organisation->update(['newsletter_domain' => 'nl.example.test', 'newsletter_domain_status' => 'verified']);
        $this->assertSame(
            'https://nl.example.test/tor/sign/'.$invitation->token,
            app(TorPublicUrlService::class)->signingUrl($invitation->fresh(['flow.organisation'])),
        );

        $mailFailureInvitation = TorInvitation::query()->create([
            'tor_flow_id' => $flow->id,
            'expected_name' => 'Mail Failure Example',
            'email' => 'mail-failure@example.test',
            'token' => str_repeat('b', 80),
        ]);
        Mail::shouldReceive('to')->twice()->andThrow(new \RuntimeException('Mailtrap unavailable'));

        $this->post(route('tor.public.sign', $mailFailureInvitation->token), [
            'terms_version' => $mailFailureInvitation->flow->termsVersion(),
            'agree' => '1', 'full_name' => 'Mail Failure Example', 'signature_method' => 'type',
            'location_consent' => '1', 'location_latitude' => '9.0765000', 'location_longitude' => '7.3986000',
            'signer_fields' => ['bank_name_ab123' => 'Example Bank', 'agreement_cd456' => '1'],
        ])->assertRedirect(route('tor.public.show', $mailFailureInvitation->token));

        $this->assertDatabaseHas('tor_invitations', ['id' => $mailFailureInvitation->id, 'status' => 'signed']);
        Storage::disk('local')->assertExists($mailFailureInvitation->fresh()->signed_pdf_path);

        $deadlineInvitation = TorInvitation::query()->create([
            'tor_flow_id' => $flow->id,
            'expected_name' => 'Deadline Example',
            'email' => 'deadline@example.test',
            'token' => str_repeat('e', 80),
        ]);
        $flow->update(['signing_deadline' => now()->subMinute()]);
        $this->get(route('tor.public.show', $deadlineInvitation->token))
            ->assertOk()
            ->assertSee('The signing window closed')
            ->assertDontSee('Complete signing');
        $flow->update(['signing_deadline' => now()->addDay()]);
        $this->get(route('tor.public.show', $deadlineInvitation->token))->assertOk();
        $flow->update(['signing_opens_at' => now()->addDay(), 'signing_deadline' => now()->addDays(2)]);
        $this->get(route('tor.public.show', $deadlineInvitation->token))
            ->assertOk()
            ->assertSee('Signing opens on')
            ->assertDontSee('Complete signing');
        $flow->update(['signing_opens_at' => now()->subMinute()]);
        $this->get(route('tor.public.show', $deadlineInvitation->token))
            ->assertOk()
            ->assertSee('Complete signing');
    }

    public function test_location_collection_is_configured_per_tor_flow(): void
    {
        Storage::fake('local');
        Mail::fake();

        $organisation = Organisation::query()->create([
            'name' => 'Location Controls Organisation',
            'slug' => 'location-controls-organisation',
            'status' => 'active',
        ]);

        $withoutLocation = TorFlow::query()->create([
            'organisation_id' => $organisation->id,
            'title' => 'No location TOR',
            'content_html' => '<p>Terms.</p>',
            'status' => 'active',
        ]);
        $withoutLocationInvitation = TorInvitation::query()->create([
            'tor_flow_id' => $withoutLocation->id,
            'expected_name' => 'No Location Signer',
            'email' => 'no-location@example.test',
            'token' => str_repeat('n', 80),
        ]);

        $this->get(route('tor.public.show', $withoutLocationInvitation->token))
            ->assertOk()
            ->assertDontSee('I consent to include my current location');
        $this->assertStringNotContainsString('google_maps_link', app(TorSignerRegisterService::class)->csv($withoutLocation));
        $this->post(route('tor.public.sign', $withoutLocationInvitation->token), [
            'terms_version' => $withoutLocationInvitation->flow->termsVersion(),
            'agree' => '1',
            'full_name' => 'No Location Signer',
            'signature_method' => 'type',
        ])->assertRedirect(route('tor.public.show', $withoutLocationInvitation->token))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('tor_invitations', [
            'id' => $withoutLocationInvitation->id,
            'status' => 'signed',
            'latitude' => null,
            'longitude' => null,
        ]);

        $optionalLocation = TorFlow::query()->create([
            'organisation_id' => $organisation->id,
            'title' => 'Optional location TOR',
            'content_html' => '<p>Terms.</p>',
            'collect_signer_location' => true,
            'require_signer_location' => false,
            'status' => 'active',
        ]);
        $optionalLocationInvitation = TorInvitation::query()->create([
            'tor_flow_id' => $optionalLocation->id,
            'expected_name' => 'Optional Location Signer',
            'email' => 'optional-location@example.test',
            'token' => str_repeat('o', 80),
        ]);

        $this->get(route('tor.public.show', $optionalLocationInvitation->token))
            ->assertOk()
            ->assertSee('I consent to include my current location')
            ->assertSee('Optional.');
        $this->post(route('tor.public.sign', $optionalLocationInvitation->token), [
            'terms_version' => $optionalLocationInvitation->flow->termsVersion(),
            'agree' => '1',
            'full_name' => 'Optional Location Signer',
            'signature_method' => 'type',
        ])->assertRedirect(route('tor.public.show', $optionalLocationInvitation->token));
        $this->assertDatabaseHas('tor_invitations', [
            'id' => $optionalLocationInvitation->id,
            'status' => 'signed',
            'latitude' => null,
            'longitude' => null,
        ]);

        $register = app(TorSignerRegisterService::class);
        $rows = array_map(fn ($line) => str_getcsv($line), explode("\n", trim($register->csv($optionalLocation))));
        $mapColumn = array_search('google_maps_link', $rows[0], true);
        $this->assertNotFalse($mapColumn);
        $this->assertSame('', $rows[1][$mapColumn]);
        $optionalLocationInvitation->update(['latitude' => '7.3741903', 'longitude' => '3.8981898']);
        $rows = array_map(fn ($line) => str_getcsv($line), explode("\n", trim($register->csv($optionalLocation))));
        $this->assertSame(count($rows[0]), count($rows[1]));
        $this->assertSame('https://www.google.com/maps/dir/?api=1&destination=7.3741903%2C3.8981898&travelmode=driving', $rows[1][$mapColumn]);

        $requiredLocation = TorFlow::query()->create([
            'organisation_id' => $organisation->id,
            'title' => 'Required location TOR',
            'content_html' => '<p>Terms.</p>',
            'collect_signer_location' => true,
            'require_signer_location' => true,
            'status' => 'active',
        ]);
        $requiredLocationInvitation = TorInvitation::query()->create([
            'tor_flow_id' => $requiredLocation->id,
            'expected_name' => 'Required Location Signer',
            'email' => 'required-location@example.test',
            'token' => str_repeat('r', 80),
        ]);

        $this->get(route('tor.public.show', $requiredLocationInvitation->token))
            ->assertOk()
            ->assertSee('I consent to include my current location')
            ->assertSee('Required to complete signing.');
        $this->post(route('tor.public.sign', $requiredLocationInvitation->token), [
            'terms_version' => $requiredLocationInvitation->flow->termsVersion(),
            'agree' => '1',
            'full_name' => 'Required Location Signer',
            'signature_method' => 'type',
        ])->assertSessionHasErrors(['location_consent', 'location_latitude', 'location_longitude']);
        $this->assertDatabaseHas('tor_invitations', [
            'id' => $requiredLocationInvitation->id,
            'status' => 'clicked',
        ]);
    }

    public function test_passport_photo_requires_a_completed_device_quality_check(): void
    {
        Storage::fake('local');
        Mail::fake();

        $organisation = Organisation::query()->create([
            'name' => 'Photo Quality Organisation',
            'slug' => 'photo-quality-organisation',
            'status' => 'active',
        ]);
        $flow = TorFlow::query()->create([
            'organisation_id' => $organisation->id,
            'title' => 'Photo quality TOR',
            'content_html' => '<p>Terms.</p>',
            'signer_fields' => [[
                'type' => 'section',
                'heading' => 'Photo',
                'instructions' => '',
                'fields' => [[
                    'handle' => 'passport_photo',
                    'label' => 'Passport photo',
                    'type' => 'passport_photo',
                    'required' => true,
                ]],
            ]],
            'status' => 'active',
        ]);
        $invitation = TorInvitation::query()->create([
            'tor_flow_id' => $flow->id,
            'expected_name' => 'Photo Signer',
            'email' => 'photo@example.test',
            'token' => str_repeat('p', 80),
        ]);

        $this->from(route('tor.public.show', $invitation->token))->post(route('tor.public.sign', $invitation->token), [
            'terms_version' => $invitation->flow->termsVersion(),
            'agree' => '1', 'full_name' => 'Photo Signer', 'signature_method' => 'type',
        ])->assertSessionHasErrors([
            'signer_fields.passport_photo' => 'Please take or upload a photo for “Passport photo”, then select “Use this photo” before completing signing.',
        ]);
        $this->view('tor.public.sign', [
            'invitation' => $invitation->load('flow.organisation'),
            'signingUnavailableMessage' => null,
            'errors' => (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag([
                'signer_fields.passport_photo' => ['Please take or upload a photo for “Passport photo”, then select “Use this photo” before completing signing.'],
            ])),
        ])
            ->assertSee('Please take or upload a photo for')
            ->assertDontSee('The signer fields.passport photo field is required.');

        $this->post(route('tor.public.sign', $invitation->token), [
            'terms_version' => $invitation->flow->termsVersion(),
            'agree' => '1',
            'full_name' => 'Photo Signer',
            'signature_method' => 'type',
            'signer_fields' => ['passport_photo' => \Illuminate\Http\UploadedFile::fake()->image('passport.jpg', 800, 800)],
        ])->assertSessionHasErrors('signer_fields.passport_photo');
        $this->assertDatabaseHas('tor_invitations', ['id' => $invitation->id, 'status' => 'pending']);
    }

    public function test_verified_bank_account_fields_are_saved_and_exported(): void
    {
        Storage::fake('local');
        Mail::fake();
        config(['services.paystack.secret_key' => 'sk_test_secret']);
        Http::fake([
            'https://api.paystack.co/bank?*' => Http::response([
                'status' => true,
                'data' => [['name' => 'Example Bank', 'code' => '058']],
            ]),
            'https://api.paystack.co/bank/resolve?*' => Http::response([
                'status' => true,
                'data' => ['account_name' => 'Ada Example'],
            ]),
        ]);
        $organisation = Organisation::query()->create([
            'name' => 'Dataphyte Insight',
            'slug' => 'dataphyte-insight',
            'status' => 'active',
        ]);
        $flow = TorFlow::query()->create([
            'organisation_id' => $organisation->id,
            'title' => 'Bank details TOR',
            'content_html' => '<p>Terms of reference.</p>',
            'internal_recipients' => [],
            'email_copy' => [
                'invitation' => 'Please review :tor_title, :full_name.',
                'signer_completion' => 'Thank you :full_name for completing :tor_title.',
                'organisation_completion' => ':full_name has completed :tor_title for :organisation_name.',
            ],
            'signer_fields' => [[
                'type' => 'section',
                'heading' => 'Payment details',
                'instructions' => '',
                'fields' => [[
                    'handle' => 'payment_account',
                    'label' => 'Payment account',
                    'help' => '',
                    'type' => 'bank_account',
                    'required' => true,
                ]],
            ]],
            'collect_signer_location' => true,
            'require_signer_location' => true,
            'status' => 'active',
        ]);
        $invitation = TorInvitation::query()->create([
            'tor_flow_id' => $flow->id,
            'expected_name' => 'Ada Example',
            'email' => 'ada@example.test',
            'token' => str_repeat('d', 80),
        ]);

        $this->get(route('tor.public.show', $invitation->token))
            ->assertOk()
            ->assertSee('Search for your bank')
            ->assertSee('Will appear after verification');
        $this->getJson(route('tor.public.banks', $invitation->token))
            ->assertOk()
            ->assertJsonPath('data.0.code', '058')
            ->assertJsonPath('meta.test_mode', true);
        $this->postJson(route('tor.public.resolve-bank-account', $invitation->token), [
            'bank_code' => '058',
            'account_number' => '0001234567',
        ])->assertOk()->assertJsonPath('data.account_name', 'Ada Example');

        $this->post(route('tor.public.sign', $invitation->token), [
            'terms_version' => $invitation->flow->termsVersion(),
            'agree' => '1', 'full_name' => 'Ada Example', 'signature_method' => 'type',
            'location_consent' => '1', 'location_latitude' => '9.0765000', 'location_longitude' => '7.3986000',
            'signer_fields' => ['payment_account' => ['bank_code' => '058', 'account_number' => '0001234567']],
        ])->assertSessionHasErrors('signer_fields.payment_account.account_name_confirmed');

        $this->post(route('tor.public.sign', $invitation->token), [
            'terms_version' => $invitation->flow->termsVersion(),
            'agree' => '1',
            'full_name' => 'Ada Example',
            'signature_method' => 'type',
            'location_consent' => '1',
            'location_latitude' => '9.0765000',
            'location_longitude' => '7.3986000',
            'signer_fields' => [
                'payment_account' => ['bank_code' => '058', 'account_number' => '0001234567', 'account_name_confirmed' => '1'],
            ],
        ])->assertRedirect(route('tor.public.show', $invitation->token));

        $this->assertEquals([
            'bank_name' => 'Example Bank',
            'bank_code' => '058',
            'account_number' => '0001234567',
            'account_name' => 'Ada Example',
            'account_name_confirmed' => true,
        ], $invitation->fresh()->signer_field_values['payment_account']);
        $csv = app(TorSignerRegisterService::class)->csv($flow);
        $headers = str_getcsv(strtok($csv, "\n"));
        $this->assertSame(['Bank', 'Account number', 'Account name'], array_slice($headers, 5, 3));
        $this->assertContains('ip_address', $headers);
        $this->assertContains('latitude', $headers);
        $this->assertContains('longitude', $headers);
        $this->assertStringContainsString('"Example Bank",0001234567,"Ada Example"', $csv);
        $freshInvitation = $invitation->fresh(['flow.organisation']);
        $this->assertSame('Please review :tor_title, :full_name.', $freshInvitation->flow->email_copy['invitation']);
        $this->assertStringContainsString('Please review Bank details TOR, Ada Example.', (new TorInvitationMail($freshInvitation))->render());
        $this->assertStringContainsString('Thank you Ada Example for completing Bank details TOR.', (new TorCompletedMail($freshInvitation, 'signer'))->render());
        $this->assertStringContainsString('Ada Example has completed Bank details TOR for Dataphyte Insight.', (new TorCompletedMail($freshInvitation, 'organisation'))->render());
        Http::assertSent(fn ($request) => $request->url() === 'https://api.paystack.co/bank/resolve?bank_code=058&account_number=0001234567');

    }
}
