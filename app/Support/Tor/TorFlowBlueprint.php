<?php

namespace App\Support\Tor;

use Illuminate\Support\Collection;
use Statamic\Facades\Blueprint;
use Statamic\Fields\Blueprint as StatamicBlueprint;

/**
 * The TOR editor is a native Statamic publish form. Keeping this definition in
 * PHP lets the company selector be limited to the operator's assigned scope.
 */
class TorFlowBlueprint
{
    public static function make(Collection $organisations, bool $editing = false, bool $allowActivation = false): StatamicBlueprint
    {
        $companyOptions = $organisations
            ->mapWithKeys(fn ($organisation) => [(string) $organisation->id => $organisation->name])
            ->all();

        return Blueprint::make('tor_flow')
            ->setNamespace('tor')
            ->setContents([
                'title' => $editing ? 'Edit TOR flow' : 'Create TOR flow',
                'tabs' => [
                    'details' => [
                        'display' => 'TOR details',
                        'sections' => [[
                            'fields' => [
                                self::field('organisation_id', ['type' => 'select', 'display' => 'Company', 'instructions' => 'The company name and logo appear on the signing page and final PDF.', 'options' => $companyOptions, 'validate' => ['required']]),
                                self::field('title', ['type' => 'text', 'display' => 'TOR title', 'instructions' => 'Use a clear title signers will recognise in their invitation email.', 'validate' => ['required', 'max:255']]),
                                self::field('content_html', ['type' => 'bard', 'display' => 'TOR content', 'instructions' => 'This is rendered on the public signing page and in every signed PDF.', 'container' => 'assets', 'buttons' => ['h2', 'h3', 'bold', 'italic', 'underline', 'unorderedlist', 'orderedlist', 'anchor', 'image'], 'save_html' => true, 'remove_empty_nodes' => 'trim', 'validate' => ['required']]),
                            ],
                        ]],
                    ],
                    'signer_fields' => [
                        'display' => 'Signer fields',
                        'sections' => [[
                            'instructions' => 'Add one section for each group of information the signer must provide. Full name, signature, signing time, email and verification code remain system-controlled.',
                            'fields' => [
                                self::field('invitation_columns', self::invitationColumnsField()),
                                self::field('signer_fields', self::signerSectionsField()),
                                self::field('signature_methods', ['type' => 'checkboxes', 'display' => 'Available signature methods', 'instructions' => 'Select at least one method. Signers can choose only from these options.', 'options' => ['snap' => 'Snap / upload a signature', 'draw' => 'Draw a signature', 'type' => 'Type full name'], 'default' => ['snap', 'draw', 'type'], 'validate' => ['required', 'array', 'min:1'], 'validate_each' => ['in:snap,draw,type']]),
                                self::field('collect_signer_location', ['type' => 'toggle', 'display' => 'Collect signer location', 'instructions' => 'Ask the signer for browser location permission and record their coordinates, accuracy and signing IP in the audit record and signer-register CSV.', 'default' => false]),
                                self::field('require_signer_location', ['type' => 'toggle', 'display' => 'Require signer location', 'instructions' => 'When enabled, the signer must consent to location access and provide coordinates before completing the TOR. This only applies when location collection is enabled.', 'default' => false]),
                            ],
                        ]],
                    ],
                    'delivery' => [
                        'display' => 'Delivery',
                        'sections' => [[
                            'fields' => [
                                self::field('signing_opens_at', ['type' => 'date', 'display' => 'Signing opens', 'instructions' => 'Optional. Leave blank for signing to open immediately when the TOR is active.', 'mode' => 'single', 'time_enabled' => true, 'time_seconds_enabled' => false, 'validate' => ['nullable', 'date']]),
                                self::field('signing_deadline', ['type' => 'date', 'display' => 'Signing closes', 'instructions' => 'Optional. Unfinished links stop accepting signatures after this date and time. Edit it later to extend or reopen the TOR.', 'mode' => 'single', 'time_enabled' => true, 'time_seconds_enabled' => false, 'validate' => ['nullable', 'date', 'after:signing_opens_at']]),
                                self::field('internal_recipients', ['type' => 'text', 'display' => 'Internal notification recipients', 'instructions' => 'Comma-separated addresses that receive each completed signed PDF.']),
                                self::field('invitation_email_subject', ['type' => 'text', 'display' => 'Invitation email subject', 'instructions' => 'The subject line recipients see for invitation emails, including resends. Leave blank to use Please sign: followed by the TOR title.', 'validate' => ['nullable', 'string', 'max:255', 'not_regex:/[\r\n]/']]),
                                self::field('invitation_email_copy', self::emailCopyField('Invitation email copy', 'Your message is sent exactly as written. Use [fullname], [email], [organisation_name], [tor_title], and [tor_link]. Any configured CSV column is also available, for example [state] or [group_link]. URLs in configured columns become clickable and are repeated as a copy-and-paste fallback; the secure signing button remains automatic.', ':organisation_name has invited you to read and sign :tor_title.')),
                                self::field('signer_completion_email_copy', self::emailCopyField('Signer completion email copy', 'Optional message shown after the greeting when the signer completes. Use :full_name, :organisation_name, and :tor_title. The original-copy button remains automatic.', 'You have just completed the signing of :tor_title.')),
                                self::field('organisation_completion_email_copy', self::emailCopyField('Organisation completion email copy', 'Optional alert message when a signer completes. Use :full_name, :organisation_name, and :tor_title. The organisation-copy button remains automatic.', ':full_name has just completed the signing of :tor_title.')),
                                ...(! $editing || $allowActivation ? [self::field('activate', ['type' => 'toggle', 'display' => $editing ? 'Activate TOR' : 'Activate now and prepare invitations', 'instructions' => $editing ? 'Make this draft available for signer imports and invitations.' : 'You can import signers after saving.', 'default' => false])] : []),
                            ],
                        ]],
                    ],
                ],
            ]);
    }

    private static function signerSectionsField(): array
    {
        return [
            'type' => 'replicator',
            'display' => 'Signer sections',
            'instructions' => 'A section heading groups the fields beneath it on the public signing form and in the signed PDF.',
            'collapse' => 'accordion',
            'previews' => true,
            'sets' => [
                'section' => [
                    'display' => 'Signer section',
                    'icon' => 'text-formatting-initial-letter',
                    'fields' => [
                        self::field('heading', ['type' => 'text', 'display' => 'Section heading', 'validate' => ['required']]),
                        self::field('instructions', ['type' => 'textarea', 'display' => 'Help text', 'instructions' => 'Optional guidance shown below the heading.']),
                        self::field('fields', [
                            'type' => 'replicator',
                            'display' => 'Fields in this section',
                            'instructions' => 'Add the signer inputs that belong under this heading.',
                            'collapse' => 'accordion',
                            'previews' => true,
                            'sets' => [
                                'text' => self::inputSet('Short text', 'A single-line response, for example Bank Name.'),
                                'textarea' => self::inputSet('Long text', 'A multi-line response.'),
                                'date' => self::inputSet('Date', 'A date selected by the signer.'),
                                'checkbox' => self::inputSet('Acknowledgement checkbox', 'An acknowledgement the signer can confirm.'),
                                'bank_account' => self::inputSet('Verified bank account', 'A bank, account number and account name verified through Paystack.'),
                                'passport_photo' => self::inputSet('Passport / face photo', 'Allows camera capture or image upload. The signer’s device checks for one clear face before the form can be submitted; the final image is stored privately in the organisation Drive folder.'),
                            ],
                        ]),
                    ],
                ],
            ],
        ];
    }

    private static function invitationColumnsField(): array
    {
        return [
            'type' => 'replicator',
            'display' => 'Invitation import columns',
            'instructions' => 'Full name and email address are always required. Add other columns that should be imported for each signer and used in invitation email copy. A Link column becomes a clickable email link and is repeated as a copy-and-paste fallback.',
            'collapse' => 'accordion',
            'previews' => true,
            'sets' => [
                'text' => [
                    'display' => 'Text column',
                    'fields' => [
                        self::field('handle', ['type' => 'hidden']),
                        self::field('label', ['type' => 'text', 'display' => 'Column title', 'instructions' => 'For example State or Gender. Its email shortcode is generated from this title.', 'validate' => ['required']]),
                        self::field('required', ['type' => 'toggle', 'display' => 'Required', 'default' => false]),
                    ],
                ],
                'link' => [
                    'display' => 'Link column',
                    'fields' => [
                        self::field('handle', ['type' => 'hidden']),
                        self::field('label', ['type' => 'text', 'display' => 'Column title', 'instructions' => 'For example Group Link. Its email shortcode becomes [group_link].', 'validate' => ['required']]),
                        self::field('required', ['type' => 'toggle', 'display' => 'Required', 'default' => false]),
                    ],
                ],
            ],
        ];
    }

    private static function inputSet(string $display, string $instructions): array
    {
        return [
            'display' => $display,
            'instructions' => $instructions,
            'fields' => [
                self::field('handle', ['type' => 'hidden']),
                self::field('label', ['type' => 'text', 'display' => 'Field label', 'validate' => ['required']]),
                self::field('help', ['type' => 'text', 'display' => 'Help text', 'instructions' => 'Optional short guidance for the signer.']),
                self::field('required', ['type' => 'toggle', 'display' => 'Required', 'default' => false]),
            ],
        ];
    }

    private static function emailCopyField(string $display, string $instructions, string $default): array
    {
        return ['type' => 'bard', 'display' => $display, 'instructions' => $instructions, 'buttons' => ['h2', 'h3', 'bold', 'italic', 'underline', 'unorderedlist', 'orderedlist', 'anchor'], 'save_html' => true, 'remove_empty_nodes' => 'trim', 'default' => $default, 'validate' => ['nullable', 'max:5000']];
    }

    private static function field(string $handle, array $field): array
    {
        return ['handle' => $handle, 'field' => $field];
    }
}
