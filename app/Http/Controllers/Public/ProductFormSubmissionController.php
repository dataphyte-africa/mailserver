<?php

namespace App\Http\Controllers\Public;

use App\Mail\SubscriptionManagementLinkMail;
use App\Models\ProductForm;
use App\Models\ProductFormSubmission;
use App\Models\Subscriber;
use App\Models\SubscriberSubGroup;
use App\Services\Forms\ApplicationWindow;
use App\Services\Forms\HostedFormFunnel;
use App\Services\Forms\ProductFormService;
use App\Services\Forms\ProductFormSubscriptionService;
use App\Services\Newsletter\GroupEngagementService;
use App\Services\Newsletter\OrganisationMailOptOut;
use App\Services\Newsletter\NewsletterConsentHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductFormSubmissionController
{
    public function __construct(
        private readonly ProductFormService $forms,
        private readonly HostedFormFunnel $funnel,
    ) {}

    public function store(string $form, Request $request, ProductFormSubscriptionService $subscriptions, ApplicationWindow $window): JsonResponse|RedirectResponse
    {
        $resolved = $this->forms->resolvePublishedForm($form);

        abort_unless($resolved?->isPublished(), 404);
        abort_if($resolved->mode !== 'subscription' && ! $window->isOpen(
            (bool) ($resolved->settings['accepting_submissions'] ?? true),
            $resolved->settings['closes_at'] ?? null,
        ), 410, 'This application is closed.');

        $email = null;
        if ($resolved->mode === 'subscription') {
            $this->forms->assertAllowedOrigin($resolved, $request);
            $email = strtolower(trim($request->validate(['email' => ['required', 'email', 'max:255']])['email']));
            if ($request->input('action') === 'manage_existing') {
                $subscriber = Subscriber::where('email', $email)->first();
                $request->session()->forget('subscription_profile_completion');
                if ($subscriber && ! in_array($subscriber->status, ['erased', 'bounced', 'complained'], true)) {
                    Mail::to($subscriber->email)->queue((new SubscriptionManagementLinkMail(
                        $subscriber,
                        $resolved->organisation,
                    ))->afterCommit());
                }

                $message = 'If this email is registered, a link to manage its preferences and details is on the way.';
                if ($request->expectsJson() || $request->wantsJson()) {
                    return response()->json(['status' => 'management_link_requested', 'success_message' => $message]);
                }

                return redirect()->back()->with('product_form_success', $message);
            }
        }

        $this->funnel->start($resolved, $request->input('_hosted_visit'));

        return $this->submit($resolved, $request, $subscriptions, $email);
    }

    private function existingReader(ProductForm $resolved, Subscriber $subscriber, Request $request, ProductFormSubscriptionService $subscriptions): JsonResponse|RedirectResponse
    {
        $request->session()->forget('subscription_profile_completion');
        $subscriptions->validateSelection($resolved, $request->all());
        if (in_array($subscriber->status, ['erased', 'bounced', 'complained'], true)) {
            throw ValidationException::withMessages([
                'email' => ['This address cannot be subscribed through a public form.'],
            ]);
        }
        Mail::to($subscriber->email)->queue((new SubscriptionManagementLinkMail(
            $subscriber,
            $resolved->organisation,
        ))->afterCommit());
        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'status' => 'management_link_sent',
                'success_message' => 'This email is already registered. Check your inbox for a link to view or update your preferences and details.',
            ]);
        }
        return redirect()->back()->with('product_form_success',
            'This email is already registered. Check your inbox for a link to view or update your preferences and details.');
    }

    private function submit(ProductForm $resolved, Request $request, ProductFormSubscriptionService $subscriptions, ?string $email): JsonResponse|RedirectResponse
    {
        $result = DB::transaction(function () use ($resolved, $request, $subscriptions, $email): array|Subscriber {
            $reader = null;
            if ($email !== null) {
                // The unique email index decides which concurrent signup may enrol this reader.
                $reader = Subscriber::query()->createOrFirst(['email' => $email]);
                if (! $reader->wasRecentlyCreated) {
                    return $reader;
                }
            }

            $submission = $this->forms->storeSubmission($resolved, $request->all(), $request);
            $subscription = $resolved->mode === 'subscription'
                ? $subscriptions->enrollSignup($resolved, $submission->payload ?? [], $request, $reader)
                : null;

            if ($subscription) {
                $reader = $subscription['subscriber'];
                app(NewsletterConsentHistory::class)->record($reader, $resolved->organisation_id, 'signup', [
                    'added' => $submission->payload['preferences'],
                    'consent' => $submission->metadata['consent'] ?? null,
                ], $submission->id);
                $profile = collect($resolved->field_definitions)->reject(fn ($field) => $field['required']
                    || $field['type'] === 'checkbox' || in_array($field['handle'], ['email', 'first_name', 'firstname', 'last_name', 'lastname'], true))
                    ->pluck('handle');
                $details = array_filter(collect($submission->payload)->only($profile)->all(), fn ($value) => $value !== null && $value !== '');
                $reader->saveReaderProfile($resolved->organisation_id, $details);
            }

            return [$submission, $subscription];
        }, 3);

        if ($result instanceof Subscriber) {
            return $this->existingReader($resolved, $result, $request, $subscriptions);
        }
        [$submission, $subscription] = $result;
        $this->funnel->complete($resolved, $request->input('_hosted_visit'), $submission);
        if ($subscription) {
            try {
                $subscription['email_sent'] = $subscriptions->notifySignup($resolved, $subscription);
            } catch (\Throwable $exception) {
                report($exception);
                $subscription['email_sent'] = false;
            }
        }

        $joined = $subscription ? $subscriptions->approvedPreferences($resolved)
            ->filter(fn ($group) => $group->subGroups->pluck('id')->intersect($submission->payload['preferences'])->isNotEmpty())
            ->map(fn ($group) => $group->product?->name ?? $group->name)->values()->all() : [];
        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'status' => $subscription ? $subscription['subscriber']->status : 'submitted',
                ...($subscription ? ['subscribed_newsletters' => $joined] : []),
                'submission_id' => $submission->getKey(),
                'subscription_status' => $subscription['status'] ?? null,
                'email_sent' => $subscription['email_sent'] ?? null,
                'success_message' => $resolved->success_message,
            ], 201);
        }

        $offerProfile = $subscription && (collect($resolved->field_definitions ?? [])
            ->contains(fn (array $field): bool => $field['handle'] !== 'email'
                && $field['type'] !== 'checkbox' && ! $field['required'])
            || $subscriptions->approvedPreferences($resolved)->count() > 1);
        if ($subscription) {
            $request->session()->forget('subscription_profile_completion');
        }
        if ($offerProfile) {
            $request->session()->put('subscription_profile_completion', [
                'form_id' => $resolved->getKey(),
                'submission_id' => $submission->getKey(),
                'subscriber_id' => $subscription['subscriber']->getKey(),
                'selected_preference_ids' => $submission->payload['preferences'] ?? [],
            ]);
        }

        return redirect()
            ->back()
            ->with($offerProfile ? 'subscription_profile_started' : 'product_form_success',
                $subscription && ! $offerProfile && $joined ? $resolved->success_message.' Subscribed to '.implode(', ', $joined).'.' : $resolved->success_message);
    }

    public function completeProfile(string $form, Request $request, ProductFormSubscriptionService $subscriptions, GroupEngagementService $engagement): RedirectResponse
    {
        $resolved = $this->forms->resolvePublishedForm($form);
        abort_unless($resolved?->isPublished() && $resolved->mode === 'subscription', 404);

        $pending = $request->session()->get('subscription_profile_completion');
        abort_unless(is_array($pending) && (int) ($pending['form_id'] ?? 0) === (int) $resolved->getKey(), 403);

        if ($request->input('action') === 'skip') {
            $request->session()->forget('subscription_profile_completion');

            return redirect()->to($this->forms->hostedPageUrl($resolved));
        }

        if ($request->input('action') === 'subscribe_recommended') {
            $recommendedIds = array_map('intval', $request->validate([
                'recommended_preferences' => ['sometimes', 'array'],
                'recommended_preferences.*' => ['integer', 'distinct'],
            ])['recommended_preferences'] ?? []);
            $available = $subscriptions->approvedPreferences($resolved)->flatMap(
                fn ($group) => $group->subGroups->modelKeys()
            )->map(fn ($id) => (int) $id)->all();
            $selected = array_map('intval', $pending['selected_preference_ids'] ?? []);
            abort_if(array_diff($recommendedIds, array_diff($available, $selected)) !== [], 422);
            $groupIds = SubscriberSubGroup::query()->whereKey(array_merge($selected, $recommendedIds))
                ->pluck('subscriber_group_id');
            abort_if($groupIds->unique()->count() !== $groupIds->count(), 422);

            if ($recommendedIds !== []) {
                $subscriber = Subscriber::query()->findOrFail($pending['subscriber_id']);
                DB::transaction(function () use ($subscriber, $resolved, $pending, $recommendedIds, $selected): void {
                    $subscriber = Subscriber::lockForUpdate()->findOrFail($subscriber->id);
                    abort_unless($subscriber->status === 'active' && ! app(OrganisationMailOptOut::class)->has($resolved->organisation_id, $subscriber->id), 422);
                    abort_unless($subscriber->subGroups()->whereKey($selected)->exists(), 422);
                    $addingGroups = SubscriberSubGroup::whereKey($recommendedIds)->pluck('subscriber_group_id');
                    abort_if($subscriber->subGroups()->where('purpose', 'preference')
                        ->whereIn('subscriber_group_id', $addingGroups)->exists(), 422);
                    foreach ($recommendedIds as $id) {
                        $subscriber->allSubGroups()->syncWithoutDetaching([$id => [
                            'subscribed_at' => now(), 'unsubscribed_at' => null,
                        ]]);
                    }
                    app(NewsletterConsentHistory::class)->record($subscriber, $resolved->organisation_id, 'add_recommendations',
                        ['added' => $recommendedIds], $pending['submission_id']);
                });
                $engagement->syncForSubscriber($subscriber->fresh(), $groupIds->all());
                $request->session()->put('subscription_profile_completion.selected_preference_ids', array_merge($selected, $recommendedIds));
            }

            return redirect()->to($this->forms->hostedPageUrl($resolved));
        }

        $rules = [];
        foreach ($resolved->field_definitions ?? [] as $field) {
            $handle = (string) $field['handle'];
            if ($handle === 'email' || $field['type'] === 'checkbox' || $field['required']) {
                continue;
            }

            $rules[$handle] = match ($field['type']) {
                'country' => ['nullable', Rule::exists('countries', 'code')],
                'select' => ['nullable', Rule::in(array_column($field['options'] ?? [], 'value'))],
                'textarea' => ['nullable', 'string', 'max:10000'],
                default => ['nullable', 'string', 'max:255'],
            };
        }
        $details = array_filter($request->validate($rules), fn ($value) => $value !== null && $value !== '');

        DB::transaction(function () use ($resolved, $pending, $details): void {
            $submission = ProductFormSubmission::query()
                ->whereKey($pending['submission_id'])
                ->where('product_form_id', $resolved->getKey())
                ->firstOrFail();
            $subscriber = Subscriber::query()
                ->whereKey($pending['subscriber_id'])->lockForUpdate()
                ->where('email', $submission->payload['email'] ?? null)
                ->firstOrFail();

            $submission->update(['payload' => array_merge($submission->payload ?? [], $details)]);

            $subscriber->saveReaderProfile($resolved->organisation_id, $details);
        });

        $request->session()->forget('subscription_profile_completion');

        return redirect()->to($this->forms->hostedPageUrl($resolved))
            ->with('subscription_profile_saved', 'Your details have been saved.');
    }
}
