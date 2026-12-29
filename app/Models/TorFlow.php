<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TorFlow extends Model
{
    public function termsVersion(): string
    {
        return hash('sha256', json_encode([
            $this->id, $this->title, $this->content_html, $this->signerSections(),
            (bool) $this->collect_signer_location, (bool) $this->require_signer_location,
        ], JSON_THROW_ON_ERROR));
    }

    public function allowedSignatureMethods(): array
    {
        $methods = $this->signature_methods;

        return $methods === null ? ['snap', 'draw', 'type'] : array_values(array_intersect(['snap', 'draw', 'type'], $methods));
    }

    public function getSignatureMethodsAttribute($value): ?array
    {
        return $value === null ? null : (is_array($value) ? $value : json_decode($value, true));
    }

    public function setSignatureMethodsAttribute($value): void
    {
        $this->attributes['signature_methods'] = $value === null ? null : json_encode($value);
    }

    protected $fillable = ['organisation_id', 'title', 'content_html', 'content_bard', 'internal_recipients', 'email_copy', 'signer_fields', 'invitation_columns', 'status', 'activated_at', 'signing_opens_at', 'signing_deadline', 'collect_signer_location', 'require_signer_location'];

    protected $casts = ['content_bard' => 'array', 'internal_recipients' => 'array', 'email_copy' => 'array', 'signer_fields' => 'array', 'invitation_columns' => 'array', 'activated_at' => 'datetime', 'signing_opens_at' => 'datetime', 'signing_deadline' => 'datetime', 'collect_signer_location' => 'boolean', 'require_signer_location' => 'boolean'];

    public function acceptsSignatures(): bool
    {
        return $this->canInviteSigners() && ! $this->signingHasNotOpened();
    }

    public function canInviteSigners(): bool
    {
        return $this->status === 'active' && ! $this->deadlineHasPassed();
    }

    public function signingHasNotOpened(): bool
    {
        return $this->signing_opens_at?->isFuture() ?? false;
    }

    public function deadlineHasPassed(): bool
    {
        return $this->signing_deadline?->isPast() ?? false;
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(TorInvitation::class);
    }

    /** @return array<int, array{type: string, heading: string, instructions: string, fields: array<int, array<string, mixed>>}> */
    public function signerSections(): array
    {
        $schema = $this->signer_fields ?? [];

        // Keep early draft flows usable while their flat schema is phased out.
        if (collect($schema)->contains(fn ($item) => ($item['type'] ?? null) === 'section')) {
            return $schema;
        }

        return $schema === [] ? [] : [[
            'type' => 'section',
            'heading' => 'Additional information',
            'instructions' => '',
            'fields' => $schema,
        ]];
    }

    /** @return array<int, array<string, mixed>> */
    public function signerInputFields(): array
    {
        return collect($this->signerSections())->flatMap(fn (array $section) => $section['fields'] ?? [])->values()->all();
    }
}
