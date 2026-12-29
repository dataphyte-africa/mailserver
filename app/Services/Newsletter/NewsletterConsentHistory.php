<?php

namespace App\Services\Newsletter;

use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;

class NewsletterConsentHistory
{
    public function record(Subscriber $subscriber, int $organisationId, string $action, array $choices, ?int $submissionId = null): void
    {
        DB::table('newsletter_consent_events')->insert([
            'subscriber_id' => $subscriber->id,
            'organisation_id' => $organisationId,
            'product_form_submission_id' => $submissionId,
            'action' => $action,
            'choices' => json_encode($choices, JSON_THROW_ON_ERROR),
            'recorded_at' => now(),
        ]);
    }
}
