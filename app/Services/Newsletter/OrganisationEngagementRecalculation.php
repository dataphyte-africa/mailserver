<?php

namespace App\Services\Newsletter;

use App\Jobs\Newsletter\RecomputeOrganisationEngagementJob;
use App\Models\OrganisationEngagementSetting;
use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

class OrganisationEngagementRecalculation
{
    public function request(int $organisationId, bool $onlyIfDue = false, bool $legacyJob = false): bool
    {
        OrganisationEngagementSetting::query()->firstOrCreate(['organisation_id' => $organisationId]);

        return DB::transaction(function () use ($organisationId, $onlyIfDue, $legacyJob) {
            $setting = $this->lockedSetting($organisationId);
            $checkpoint = $setting->checkpoint;
            if ($legacyJob && ($checkpoint || ! in_array($setting->last_status, ['queued', 'running'], true))) {
                return false;
            }

            if ($checkpoint) {
                // A delayed or lost delivery can be reissued with the same page token.
                if ($setting->updated_at->gt(now()->subHour())) {
                    return false;
                }
                $setting->touch();
            } else {
                if ($onlyIfDue && $setting->last_recalculated_at?->addDays($setting->interval_days)->isFuture()) {
                    return false;
                }

                $checkpoint = [
                    'token' => (string) Str::uuid(),
                    'group' => 0,
                    'subscriber' => 0,
                    'max_group' => (int) SubscriberGroup::where('organisation_id', $organisationId)->max('id'),
                    'max_subscriber' => (int) Subscriber::max('id'),
                ];
                $setting->update([
                    'checkpoint' => $checkpoint, 'last_requested_at' => now(),
                    'last_status' => 'queued', 'last_error' => null,
                ]);
            }

            $this->dispatchPage($organisationId, $checkpoint['token']);

            return true;
        });
    }

    public function advance(int $organisationId, string $token, GroupEngagementService $engagement): void
    {
        DB::transaction(function () use ($organisationId, $token, $engagement) {
            $setting = $this->lockedSetting($organisationId);
            $page = $setting?->checkpoint;
            if (($page['token'] ?? null) !== $token) {
                return;
            }

            $group = SubscriberGroup::where('organisation_id', $organisationId)->whereNull('archived_at')
                ->whereBetween('id', [$page['group'], $page['max_group']])->orderBy('id')->first();
            if (! $group) {
                $setting->update([
                    'checkpoint' => null, 'last_status' => 'complete',
                    'last_recalculated_at' => now(), 'last_error' => null,
                ]);

                return;
            }

            $after = $group->id === $page['group'] ? $page['subscriber'] : 0;
            $last = $engagement->recalculatePage($group, $after, $page['max_subscriber']);
            $page['group'] = $last === null ? $group->id + 1 : $group->id;
            $page['subscriber'] = $last ?? 0;
            $page['token'] = (string) Str::uuid();
            $setting->update(['checkpoint' => $page, 'last_status' => 'running']);
            $this->dispatchPage($organisationId, $page['token']);
        });
    }

    public function fail(int $organisationId, string $token, Throwable $exception): void
    {
        OrganisationEngagementSetting::where('organisation_id', $organisationId)
            ->where('checkpoint->token', $token)
            ->update([
                'checkpoint' => null, 'last_status' => 'failed',
                'last_error' => mb_substr($exception->getMessage(), 0, 2000),
            ]);
    }

    private function dispatchPage(int $organisationId, string $token): void
    {
        $job = RecomputeOrganisationEngagementJob::dispatch($organisationId, $token);
        if (Queue::connection() instanceof SyncQueue) {
            $job->afterCommit();
        } else {
            // A failed push rolls back the page. An early delivery on another
            // connection waits on the setting lock and verifies the committed token.
            $job->beforeCommit();
        }
    }

    private function lockedSetting(int $organisationId): ?OrganisationEngagementSetting
    {
        return OrganisationEngagementSetting::where('organisation_id', $organisationId)->lockForUpdate()->first();
    }
}
