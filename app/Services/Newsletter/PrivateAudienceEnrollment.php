<?php

namespace App\Services\Newsletter;

use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrivateAudienceEnrollment
{
    public function enroll(SubscriberGroup $group, array $data, GroupEngagementService $engagement): bool
    {
        [$subscriber, $added] = DB::transaction(function () use ($group, $data): array {
            $subscriber = Subscriber::query()->firstOrCreate(
                ['email' => strtolower(trim($data['email']))],
                ['first_name' => $data['first_name'] ?? null, 'last_name' => $data['last_name'] ?? null, 'status' => 'active'],
            );
            if (in_array($subscriber->status, ['unsubscribed', 'bounced', 'complained', 'erased'], true)) {
                throw ValidationException::withMessages(['email' => 'This address is unsubscribed or suppressed and cannot be added.']);
            }
            if (app(OrganisationMailOptOut::class)->has((int) $group->organisation_id, (int) $subscriber->getKey())) {
                throw ValidationException::withMessages(['email' => 'This address opted out of this organisation.']);
            }
            $members = $group->subGroups()->where('slug', 'members')->where('purpose', 'preference')->firstOrFail();
            $existing = $subscriber->allSubGroups()->whereKey($members->getKey())->first();
            if ($existing !== null && $existing->pivot->unsubscribed_at !== null) {
                throw ValidationException::withMessages(['email' => 'This address previously left this private audience.']);
            }
            if ($existing === null) {
                $subscriber->allSubGroups()->attach($members->getKey(), [
                    'subscribed_at' => now(), 'private_source' => $data['source'],
                ]);
            }

            return [$subscriber, $existing === null];
        });
        if ($added) {
            $engagement->sync($subscriber, $group);
        }

        return $added;
    }

}
