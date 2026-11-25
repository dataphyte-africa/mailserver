<?php

namespace App\Services\Tor;

use App\Models\TorFlow;
use App\Models\TorInvitation;

class TorSignerRegisterService
{
    public function __construct(private readonly TorPublicUrlService $urls) {}

    public function csv(TorFlow $flow): string
    {
        $stream = fopen('php://temp', 'r+');
        $fields = $flow->signerInputFields();
        $invitationColumns = $flow->invitation_columns ?? [];
        $usesLegacyProfileColumns = $invitationColumns === [];
        $headers = [
            'full_name',
            ...($usesLegacyProfileColumns ? ['state', 'position', 'phone_number'] : []),
            'email',
            ...$this->invitationHeaders($invitationColumns),
            ...$this->fieldHeaders($fields),
            'status', 'signed_at', 'ip_address', 'latitude', 'longitude', 'location_accuracy_m', 'location_captured_at',
            ...($flow->collect_signer_location ? ['google_maps_link'] : []),
            'unique_link', 'signer_copy_link', 'company_copy_link',
        ];
        fputcsv($stream, $headers, ',', '"', '\\');

        $flow->invitations()->orderBy('email')->get()->each(function (TorInvitation $invitation) use ($stream, $fields, $invitationColumns, $usesLegacyProfileColumns, $flow): void {
            $signedCopy = $invitation->isComplete() && $invitation->signed_pdf_path
                ? $this->urls->signedCopyUrl($invitation)
                : '';

            fputcsv($stream, [
                $this->csvValue($invitation->signer_name ?: $invitation->expected_name),
                ...($usesLegacyProfileColumns ? [$this->csvValue($invitation->state), $this->csvValue($invitation->position), $this->csvValue($invitation->phone_number)] : []),
                $this->csvValue($invitation->email),
                ...collect($invitationColumns)->map(fn (array $column) => $this->csvValue($invitation->invitation_values[$column['handle']] ?? null))->all(),
                ...collect($fields)->flatMap(fn (array $field) => $this->fieldValues(
                    $invitation->signer_field_values[$field['handle']] ?? null,
                    $field['type'] ?? 'text',
                ))->map(fn ($value) => $this->csvValue($value))->all(),
                $this->csvValue($invitation->status),
                $invitation->signed_at?->toIso8601String() ?? '',
                $this->csvValue($invitation->ip_address),
                $invitation->latitude ?? '',
                $invitation->longitude ?? '',
                $invitation->location_accuracy ?? '',
                $invitation->location_captured_at?->toIso8601String() ?? '',
                ...($flow->collect_signer_location ? [$invitation->latitude !== null && $invitation->longitude !== null
                    ? 'https://www.google.com/maps/dir/?'.http_build_query(['api' => 1, 'destination' => $invitation->latitude.','.$invitation->longitude, 'travelmode' => 'driving'], '', '&', PHP_QUERY_RFC3986)
                    : ''] : []),
                $this->urls->signingUrl($invitation),
                $signedCopy,
                $signedCopy,
            ], ',', '"', '\\');
        });

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** @param array<int, array<string, mixed>> $columns */
    private function invitationHeaders(array $columns): array
    {
        return collect($columns)->map(fn (array $column) => $column['label'] ?? 'Additional information')->all();
    }

    public function filename(TorFlow $flow, bool $final): string
    {
        $suffix = $final ? 'final-signer-register' : 'signer-register';

        return str($flow->title)->slug()->append('-'.$suffix.'.csv')->toString();
    }

    /** @param array<int, array<string, mixed>> $fields */
    private function fieldHeaders(array $fields): array
    {
        $used = array_fill_keys(['full_name', 'state', 'position', 'phone_number', 'email', 'status', 'signed_at', 'ip_address', 'latitude', 'longitude', 'location_accuracy_m', 'location_captured_at', 'unique_link', 'signer_copy_link', 'company_copy_link'], 1);

        return collect($fields)->flatMap(function (array $field) use (&$used): array {
            if (($field['type'] ?? 'text') === 'bank_account') {
                return [
                    $this->uniqueHeader('Bank', $used),
                    $this->uniqueHeader('Account number', $used),
                    $this->uniqueHeader('Account name', $used),
                ];
            }

            if (($field['type'] ?? 'text') === 'passport_photo') {
                return [$this->uniqueHeader($field['label'].' link', $used)];
            }

            return [$this->uniqueHeader($field['label'] ?? 'additional_information', $used)];
        })->all();
    }

    /** @param array<string, int> $used */
    private function uniqueHeader(string $label, array &$used): string
    {
        $label = trim($label);
        $label = $label !== '' ? $label : 'Additional information';
        $key = str($label)
                ->ascii()
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '_')
                ->trim('_')
                ->toString();
        $key = $key !== '' ? $key : 'additional_information';
        $used[$key] = ($used[$key] ?? 0) + 1;

        return $used[$key] === 1 ? $label : $label.' ('.$used[$key].')';
    }

    /** @return array<int, string> */
    private function fieldValues(mixed $value, string $type): array
    {
        if ($type === 'bank_account') {
            $value = is_array($value) ? $value : [];

            return [
                (string) ($value['bank_name'] ?? ''),
                (string) ($value['account_number'] ?? ''),
                (string) ($value['account_name'] ?? ''),
            ];
        }

        if ($type === 'checkbox') {
            return [$value ? 'Yes' : 'No'];
        }

        if ($type === 'passport_photo') {
            return [(string) (is_array($value) ? ($value['drive_url'] ?? '') : '')];
        }

        return [(string) $value];
    }

    private function csvValue(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return preg_match('/^[=+\-@]/', $value) ? "'{$value}" : $value;
    }
}
