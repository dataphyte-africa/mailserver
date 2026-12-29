<?php

namespace App\Services\Tor;

use App\Models\TorInvitation;
use App\Models\WebhookLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        $this->assertAcceptable($invitation, $data);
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
                $this->assertAcceptable($invitation, $data);

                $signatureData = $this->signatureData($data, $signatureUpload);
                $code = hash('sha256', Str::uuid()->toString().config('app.key'));
                $invitation->accepted_terms_version = $data['terms_version'];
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
                DB::afterRollBack(fn () => Storage::disk('local')->delete($path));
                $bytes = Storage::disk('local')->get($path);
                if (! is_string($bytes) || $bytes === '') {
                    throw new \RuntimeException('The signed TOR PDF could not be stored.');
                }
                $invitation->update(['signed_pdf_path' => $path, 'document_hash' => hash('sha256', $bytes)]);
                app(TorCopyDeliveryService::class)->record($invitation);
                $invitation->refresh();

                return $invitation;
            });
        } catch (Throwable $exception) {
            foreach ($uploadedPhotoIds as $fileId) {
                try {
                    $drive->delete($fileId);
                } catch (Throwable $cleanupError) {
                    Log::error('TOR passport photo cleanup needs a retry.', [
                        'invitation_id' => $invitation->id, 'drive_file_id' => $fileId, 'exception' => $cleanupError::class,
                    ]);
                }
            }

            throw $exception;
        }

        DB::afterCommit(function () use ($completedInvitation) {
            try {
                app(TorCopyDeliveryService::class)->sendDue($completedInvitation->id);
            } catch (Throwable $exception) {
                report($exception);
            }
        });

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
        $eligible = TorInvitation::whereKey($invitation->id)->whereNull('signed_at')->whereNotIn('status', ['signed', 'revoked']);
        if ($event === 'delivered') {
            $eligible->where('status', 'sent')->update(['status' => 'delivered', 'delivered_at' => $at]);
        }
        if ($event === 'clicked') {
            $eligible->update(['status' => 'clicked', 'clicked_at' => $invitation->clicked_at ?? $at, 'delivered_at' => $invitation->delivered_at ?? $at]);
        }
        if (in_array($event, ['bounced', 'failed'], true)) {
            $eligible->update(['status' => $event]);
        }

        return true;
    }

    public function assertAcceptable(TorInvitation $invitation, array $data): void
    {
        abort_if($invitation->isComplete(), 422, 'This TOR has already been signed.');
        abort_if($invitation->status === 'revoked', 403, 'This signing link has been revoked.');
        abort_unless($invitation->flow->acceptsSignatures(), 403, 'This TOR is not currently available for signing.');
        if (! in_array($data['signature_method'], $invitation->flow->allowedSignatureMethods(), true)) {
            throw ValidationException::withMessages(['signature_method' => 'Select a signature method currently allowed for this TOR.']);
        }
        if (($data['terms_version'] ?? null) !== $invitation->flow->termsVersion()) {
            throw ValidationException::withMessages(['terms_version' => 'The terms have changed or your form has expired. Review the current terms before signing.']);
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
            $path = $upload?->store('tor-signatures', 'local');
            if (! $path) {
                throw new \RuntimeException('The signature image could not be stored.');
            }
            DB::afterRollBack(fn () => Storage::disk('local')->delete($path));

            return $path;
        }

        return $data['signature_method'] === 'draw' ? $data['signature_drawn'] : $data['full_name'];
    }
}
