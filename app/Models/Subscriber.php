<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Subscriber extends Model
{
    use HasFactory;
    protected $fillable = [
        'email', 'first_name', 'last_name', 'status',
        'confirmation_token', 'confirmed_at', 'unsubscribed_at',
        'pending_confirmation_resend_count', 'pending_confirmation_last_resent_at',
        'pending_confirmation_expires_at', 'pending_lifecycle_state',
        'ip_address', 'user_agent', 'metadata',
        'engagement_score', 'engagement_rating', 'last_engaged_at',
    ];

    protected $casts = [
        'confirmed_at'    => 'datetime',
        'unsubscribed_at' => 'datetime',
        'pending_confirmation_resend_count' => 'integer',
        'pending_confirmation_last_resent_at' => 'datetime',
        'pending_confirmation_expires_at' => 'datetime',
        'metadata'        => 'array',
        'last_engaged_at' => 'datetime',
    ];

    public function subGroups(): BelongsToMany
    {
        return $this->belongsToMany(SubscriberSubGroup::class, 'subscriber_sub_group')
            ->withPivot(['subscribed_at', 'unsubscribed_at', 'private_source'])
            ->wherePivotNull('unsubscribed_at');
    }

    public function allSubGroups(): BelongsToMany
    {
        return $this->belongsToMany(SubscriberSubGroup::class, 'subscriber_sub_group')
            ->withPivot(['subscribed_at', 'unsubscribed_at', 'private_source']);
    }

    public function saveReaderProfile(int $organisationId, array $details): void
    {
        $metadata = $this->metadata ?? [];
        foreach ($details as $handle => $value) {
            if (in_array($handle, ['first_name', 'firstname'], true)) {
                $this->first_name = $value;
            } elseif (in_array($handle, ['last_name', 'lastname'], true)) {
                $this->last_name = $value;
            } else {
                $metadata['reader_profiles'][$organisationId][$handle] = $value;
            }
        }
        if ($details !== []) {
            $this->metadata = $metadata;
            $this->save();
        }
    }

    public function campaignSends(): HasMany
    {
        return $this->hasMany(CampaignSend::class);
    }

    public function groupEngagements(): HasMany
    {
        return $this->hasMany(SubscriberGroupEngagement::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}") ?: $this->email;
    }

    public function sendStats(): array
    {
        return $this->campaignSends()
            ->selectRaw('
                COUNT(*) as total_sent,
                SUM(status IN ("delivered","opened","clicked")) as total_delivered,
                SUM(status IN ("failed","bounced")) as total_failed,
                SUM(opened_at IS NOT NULL) as total_opened
            ')
            ->first()
            ->toArray();
    }

    public function ensureConfirmationToken(): string
    {
        if (filled($this->confirmation_token)) {
            return $this->confirmation_token;
        }

        $token = (string) Str::uuid();

        if ($this->exists) {
            $this->forceFill(['confirmation_token' => $token])->save();
        } else {
            $this->confirmation_token = $token;
        }

        return $token;
    }
}
