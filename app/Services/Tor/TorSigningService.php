<?php

namespace App\Services\Tor;

use App\Mail\TorCompletedMail;
use App\Models\TorInvitation;
use App\Models\WebhookLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class TorSigningService
{
    private const MAX_DRAWN_SIGNATURE_LENGTH = 200000;
    private const MAX_DRAWN_SIGNATURE_SIDE = 4096;
    private const MAX_DRAWN_SIGNATURE_PIXELS = 4194304;

    /** @param array<string, UploadedFile> $passportPhotos */
    public function complete(TorInvitation $invitation, array $data, ?UploadedFile $signatureUpload, string $ip, array $passportPhotos = [], ?GoogleDriveOrganisationUploadStorage $drive = null): TorInvitation
    {
        $invitation = TorInvitation::query()->with('flow')->findOrFail($invitation->id);
        $this->assertAcceptable($invitation, $data['signature_method']);
        if ($data['signature_method'] === 'draw') {
            $this->validateDrawnSignature($data['signature_drawn'] ?? null);
        }

        $drive ??= app(GoogleDriveOrganisationUploadStorage::class);
        $uploadedPhotoIds = [];

        try {
            if ($passportPhotos !== []) {
                $invitation->loadMissing('flow.organisation');
                foreach ($passportPhotos as $handle => $photo) {
                    $stored = $drive->uploadTorPassportPhoto(
                        $photo, $invitation->flow, $invitation->flow->organisation, $invitation->id,
                        $data['full_name'] ?? $invitation->expected_name ?? '',
                    );
                    $data['signer_field_values'][$handle] = [
                        'drive_file_id' => $stored['id'],
                        'drive_url' => $stored['url'],
                        'filename' => $stored['filename'],
                    ];
                    $uploadedPhotoIds[] = $stored['id'];
                }
            }

            $completedInvitation = DB::transaction(function () use ($invitation, $data, $signatureUpload, $ip, $passportPhotos): TorInvitation {
                $invitation = TorInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
                $invitation->setRelation('flow', $invitation->flow()->sharedLock()->firstOrFail());
                $this->assertAcceptable($invitation, $data['signature_method']);

                $signatureData = $this->signatureData($data, $signatureUpload);
                $code = hash('sha256', Str::uuid()->toString().config('app.key'));
                $invitation->fill([
                    'status' => 'signed', 'signer_name' => $data['full_name'], 'signature_method' => $data['signature_method'],
                    'signature_data' => $signatureData, 'signer_field_values' => $data['signer_field_values'] ?? [],
                    'verification_code' => $code, 'signed_at' => now(), 'ip_address' => $ip,
                    'latitude' => $data['signing_location']['latitude'] ?? null,
                    'longitude' => $data['signing_location']['longitude'] ?? null,
                    'location_accuracy' => $data['signing_location']['accuracy'] ?? null,
                    'location_captured_at' => $data['signing_location']['captured_at'] ?? null,
                ])->save();

                $path = app(TorPdfService::class)->generate($invitation, $passportPhotos);
                $invitation->update(['signed_pdf_path' => $path, 'document_hash' => hash('sha256', Storage::disk('local')->get($path))]);
                $invitation->refresh();

                return $invitation;
            });
        } catch (Throwable $exception) {
            foreach ($uploadedPhotoIds as $fileId) {
                $drive->delete($fileId);
            }

            throw $exception;
        }

        $this->sendCompletedCopies($completedInvitation);

        return $completedInvitation;
    }

    public function applyWebhookEvent(WebhookLog $log, string $event): bool
    {
        if (! in_array($event, ['delivered', 'clicked', 'bounced', 'failed'], true)) {
            return false;
        }
        $invitation = $log->transaction_id
            ? TorInvitation::query()->where('elastic_email_transaction_id', $log->transaction_id)->first()
            : null;
        $invitation ??= TorInvitation::query()
            ->where('email', $log->to_email)
            ->whereIn('status', ['sent', 'delivered', 'clicked'])
            ->latest('sent_at')->first();
        if (! $invitation) {
            return false;
        }
        $at = now();
        if ($event === 'delivered' && $invitation->status === 'sent') {
            $invitation->update(['status' => 'delivered', 'delivered_at' => $at]);
        }
        if ($event === 'clicked' && $invitation->status !== 'signed') {
            $invitation->update(['status' => 'clicked', 'clicked_at' => $invitation->clicked_at ?? $at, 'delivered_at' => $invitation->delivered_at ?? $at]);
        }
        if (in_array($event, ['bounced', 'failed'], true) && $invitation->status !== 'signed') {
            $invitation->update(['status' => $event]);
        }

        return true;
    }

    private function assertAcceptable(TorInvitation $invitation, string $method): void
    {
        abort_if($invitation->isComplete() || $invitation->signed_at !== null, 422, 'This TOR has already been signed.');
        abort_if($invitation->status === 'revoked', 403, 'This signing link has been revoked.');
        abort_unless($invitation->flow->acceptsSignatures(), 403, 'This TOR is not currently available for signing.');
        if (! in_array($method, $invitation->flow->allowedSignatureMethods(), true)) {
            throw ValidationException::withMessages(['signature_method' => 'Select a signature method currently allowed for this TOR.']);
        }
    }

    private function validateDrawnSignature(?string $value): void
    {
        $prefix = 'data:image/png;base64,';
        $error = 'Please draw your signature again.';
        if ($value === null || strlen($value) > self::MAX_DRAWN_SIGNATURE_LENGTH || ! str_starts_with($value, $prefix)) {
            throw ValidationException::withMessages(['signature_drawn' => $error]);
        }

        $encoded = substr($value, strlen($prefix));
        $bytes = base64_decode($encoded, true);
        $info = $bytes === false || $bytes === '' ? false : @getimagesizefromstring($bytes);
        if (! $info || $info[2] !== IMAGETYPE_PNG || base64_encode($bytes) !== $encoded
            || $info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_DRAWN_SIGNATURE_SIDE || $info[1] > self::MAX_DRAWN_SIGNATURE_SIDE
            || $info[0] * $info[1] > self::MAX_DRAWN_SIGNATURE_PIXELS
            || ! str_ends_with($bytes, hex2bin('0000000049454e44ae426082'))
            || ! @imagecreatefromstring($bytes)) {
            throw ValidationException::withMessages(['signature_drawn' => $error]);
        }
    }

    private function signatureData(array $data, ?UploadedFile $upload): string
    {
        if ($data['signature_method'] === 'snap') {
            return $upload->store('tor-signatures', 'local');
        }

        return $data['signature_method'] === 'draw' ? $data['signature_drawn'] : $data['full_name'];
    }

    private function sendCompletedCopies(TorInvitation $invitation): void
    {
        $invitation->loadMissing('flow.organisation');
        $recipients = [[
            'email' => $invitation->email,
            'copy_type' => 'signer',
        ]];

        foreach ($invitation->flow->internal_recipients ?? [] as $recipient) {
            $recipients[] = ['email' => $recipient, 'copy_type' => 'organisation'];
        }

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient['email'])->send(new TorCompletedMail($invitation, $recipient['copy_type']));
            } catch (\Throwable $exception) {
                Log::warning('TOR completion email could not be sent after signing was recorded.', [
                    'invitation_id' => $invitation->id,
                    'recipient' => $recipient['email'],
                    'copy_type' => $recipient['copy_type'],
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }
}
