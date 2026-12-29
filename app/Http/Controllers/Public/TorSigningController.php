<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Mail\TorInvitationMail;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use App\Services\Tor\TorPdfService;
use App\Services\Tor\TorSigningService;
use App\Services\Tor\TorPublicUrlService;
use App\Services\Tor\PaystackAccountService;
use App\Services\Tor\GoogleDriveOrganisationUploadStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TorSigningController extends Controller
{
    public function access(TorFlow $torFlow): View
    {
        abort_unless($torFlow->canInviteSigners(), 404);

        return view('tor.public.access', ['torFlow' => $torFlow, 'signingUnavailableMessage' => $this->signingUnavailableMessage($torFlow)]);
    }

    public function requestAccess(TorFlow $torFlow, Request $request): RedirectResponse
    {
        abort_unless($torFlow->canInviteSigners(), 404);
        $data = $request->validate(['email' => ['required', 'email']]);
        $invitation = $torFlow->invitations()->where('email', strtolower($data['email']))->first();

        if ($invitation && ! $invitation->isComplete() && $invitation->status !== 'revoked') {
            Mail::to($invitation->email)->send(new TorInvitationMail($invitation));
        }

        return back()->with('success', 'If your email is authorised, a secure signing link has been sent to it.');
    }

    public function show(string $token, Request $request): View
    {
        $invitation = $this->invitationForToken($token)->load('flow.organisation');
        abort_if($invitation->status === 'revoked', 403, 'This signing link has been revoked.');
        $signingUnavailableMessage = ! $invitation->isComplete() ? $this->signingUnavailableMessage($invitation->flow) : null;
        if (! $invitation->isComplete() && $invitation->status !== 'clicked') {
            TorInvitation::whereKey($invitation->id)->whereNull('signed_at')->whereNotIn('status', ['signed', 'revoked', 'clicked'])
                ->update(['status' => 'clicked', 'clicked_at' => now(), 'delivered_at' => $invitation->delivered_at ?? now()]);
        }

        return view('tor.public.sign', compact('invitation', 'signingUnavailableMessage'));
    }

    public function sign(string $token, Request $request, TorSigningService $signing): RedirectResponse
    {
        $invitation = $this->invitationForToken($token)->load('flow.organisation');
        $collectLocation = $invitation->flow->collect_signer_location;
        $requireLocation = $collectLocation && $invitation->flow->require_signer_location;
        $data = $request->validate([
            'agree' => ['accepted'],
            'terms_version' => ['required', 'string', 'size:64'],
            'full_name' => ['required', 'string', 'max:255'],
            'signature_method' => ['required', \Illuminate\Validation\Rule::in($invitation->flow->allowedSignatureMethods())],
            'signature_drawn' => ['required_if:signature_method,draw', 'nullable', 'string', 'max:200000'],
            'signature_upload' => ['nullable', 'image', 'max:5120'],
            'location_consent' => $requireLocation ? ['required', 'accepted'] : ($collectLocation ? ['sometimes', 'accepted'] : ['nullable']),
            'location_latitude' => $requireLocation ? ['required', 'numeric', 'between:-90,90'] : ['nullable', 'numeric', 'between:-90,90', 'required_with:location_longitude'],
            'location_longitude' => $requireLocation ? ['required', 'numeric', 'between:-180,180'] : ['nullable', 'numeric', 'between:-180,180', 'required_with:location_latitude'],
            'location_accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);
        if ($data['signature_method'] === 'snap') {
            $request->validate(['signature_upload' => ['required', 'image', 'max:5120']]);
        }
        $signing->assertAcceptable($invitation, $data);
        $signerFields = $this->validateSignerFields($request, $invitation, app(PaystackAccountService::class));
        $data['signer_field_values'] = $signerFields['values'];
        $data['signing_location'] = $collectLocation && ! empty($data['location_consent']) && isset($data['location_latitude'], $data['location_longitude'])
            ? [
                'latitude' => $data['location_latitude'],
                'longitude' => $data['location_longitude'],
                'accuracy' => $data['location_accuracy'] ?? null,
                'captured_at' => now(),
            ]
            : null;
        $signing->complete($invitation, $data, $request->file('signature_upload'), (string) $request->ip(), $signerFields['passport_photos'], app(GoogleDriveOrganisationUploadStorage::class));

        return redirect()->to(route('tor.public.show', $token, false))->with('success', 'Your TOR has been signed.');
    }

    public function banks(string $token, PaystackAccountService $paystack): array
    {
        $invitation = $this->invitationForToken($token);
        abort_if($invitation->isComplete() || $invitation->status === 'revoked' || ! $invitation->flow->acceptsSignatures(), 403);

        return ['data' => $paystack->banks(), 'meta' => ['test_mode' => $paystack->isTestMode()]];
    }

    public function resolveBankAccount(string $token, Request $request, PaystackAccountService $paystack): array
    {
        $invitation = $this->invitationForToken($token);
        abort_if($invitation->isComplete() || $invitation->status === 'revoked' || ! $invitation->flow->acceptsSignatures(), 403);
        $data = $request->validate([
            'bank_code' => ['required', 'string', 'max:20'],
            'account_number' => ['required', 'regex:/^\\d{10}$/'],
        ]);

        return ['data' => $paystack->resolve($data['bank_code'], $data['account_number'])];
    }

    public function download(string $token, TorPublicUrlService $urls)
    {
        $invitation = $this->invitationForToken($token);
        abort_if($invitation->status === 'revoked', 403, 'This signing link has been revoked.');
        if (! $invitation->isComplete()) {
            return redirect()
                ->to(route('tor.public.show', $token, false))
                ->withErrors(['download' => 'This Terms of Reference has not been completed yet. Complete signing before downloading the record.']);
        }

        $bytes = app(TorPdfService::class)->verifiedBytes($invitation);
        if ($bytes === null) {
            return redirect()
                ->to(route('tor.public.show', $token, false))
                ->withErrors(['download' => 'Your signing record is complete, but its PDF is temporarily unavailable. Please contact the organisation.']);
        }

        return response()->streamDownload(static function () use ($bytes) {
            echo $bytes;
        }, $urls->signedCopyFilename($invitation), ['Content-Type' => 'application/pdf']);
    }

    private function invitationForToken(string $token): TorInvitation
    {
        $invitation = TorInvitation::where('token', $token)->firstOrFail();
        // The indexed lookup may use a case-insensitive database collation.
        abort_unless(hash_equals($invitation->token, $token), 404);

        return $invitation;
    }

    /** @return array{values: array<string, mixed>, passport_photos: array<string, \Illuminate\Http\UploadedFile>} */
    private function validateSignerFields(Request $request, TorInvitation $invitation, PaystackAccountService $paystack): array
    {
        $rules = [];
        $messages = [];
        $attributes = [];
        $bankFields = [];
        $passportPhotoFields = [];
        foreach ($invitation->flow->signerInputFields() as $field) {
            $key = 'signer_fields.'.$field['handle'];
            $attributes[$key] = $field['label'];
            if ($field['type'] === 'bank_account') {
                $rules[$key.'.bank_code'] = ! empty($field['required']) ? ['required', 'string', 'max:20'] : ['nullable', 'string', 'max:20'];
                $rules[$key.'.account_number'] = ! empty($field['required']) ? ['required', 'regex:/^\\d{10}$/'] : ['nullable', 'regex:/^\\d{10}$/'];
                $rules[$key.'.account_name_confirmed'] = ! empty($field['required']) ? ['required', 'accepted'] : ['nullable', 'accepted'];
                $bankFields[] = $field;
                continue;
            }
            if ($field['type'] === 'passport_photo') {
                $messages[$key.'.required'] = 'Please take or upload a photo for “'.$field['label'].'”, then select “Use this photo” before completing signing.';
                $messages[$key.'.image'] = 'The photo for “'.$field['label'].'” could not be read. Please choose a JPG, PNG or WebP image.';
                $messages[$key.'.mimes'] = 'Please use a JPG, PNG or WebP image for “'.$field['label'].'”.';
                $messages[$key.'.max'] = 'The photo for “'.$field['label'].'” must be 5 MB or smaller.';
                $messages[$key.'.uploaded'] = 'The photo for “'.$field['label'].'” could not be uploaded. Please choose an image smaller than 5 MB and try again.';
                $rules[$key] = ! empty($field['required']) ? ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'] : ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];
                $passportPhotoFields[] = $field;
                continue;
            }
            $rules[$key] = match ($field['type']) {
                'checkbox' => ! empty($field['required']) ? ['accepted'] : ['nullable', 'accepted'],
                'date' => ! empty($field['required']) ? ['required', 'date'] : ['nullable', 'date'],
                default => ! empty($field['required']) ? ['required', 'string', 'max:2000'] : ['nullable', 'string', 'max:2000'],
            };
        }

        $values = $rules === [] ? [] : ($request->validate($rules, $messages, $attributes)['signer_fields'] ?? []);
        foreach ($bankFields as $field) {
            $value = $values[$field['handle']] ?? [];
            if (blank($value['bank_code'] ?? null) && blank($value['account_number'] ?? null)) {
                continue;
            }

            if (empty($value['account_name_confirmed'])) {
                throw ValidationException::withMessages(['signer_fields.'.$field['handle'].'.account_name_confirmed' => 'Confirm that the resolved account name is correct.']);
            }

            $bank = collect($paystack->banks())->firstWhere('code', $value['bank_code']);
            if (! $bank) {
                throw ValidationException::withMessages(['signer_fields.'.$field['handle'].'.bank_code' => 'Select a valid bank.']);
            }

            try {
                $resolvedAccount = $paystack->resolve($bank['code'], $value['account_number']);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    'signer_fields.'.$field['handle'].'.account_number' => $exception->errors()['bank_account'][0] ?? 'We could not verify that bank account. Check the bank and account number, then try again.',
                ]);
            }

            $values[$field['handle']] = [
                'bank_name' => $bank['name'],
                'bank_code' => $bank['code'],
                'account_number' => $value['account_number'],
                'account_name' => $resolvedAccount['account_name'],
                'account_name_confirmed' => true,
            ];
        }

        $passportPhotos = [];
        foreach ($passportPhotoFields as $field) {
            $handle = $field['handle'];
            $photo = $request->file('signer_fields.'.$handle);
            if (! $photo) {
                continue;
            }
            if ($request->input('signer_field_quality.'.$handle) !== 'passed') {
                throw ValidationException::withMessages(['signer_fields.'.$handle => 'Use a well-lit photo with one clear face before continuing.']);
            }
            $passportPhotos[$handle] = $photo;
            unset($values[$handle]);
        }

        return ['values' => $values, 'passport_photos' => $passportPhotos];
    }

    private function signingUnavailableMessage(TorFlow $flow): ?string
    {
        if ($flow->signingHasNotOpened()) {
            return 'Signing opens on '.$flow->signing_opens_at->format('d M Y, H:i').'.';
        }

        if ($flow->deadlineHasPassed()) {
            return 'The signing window closed on '.$flow->signing_deadline->format('d M Y, H:i').'.';
        }

        return $flow->acceptsSignatures() ? null : 'This TOR is not currently accepting signatures.';
    }
}
