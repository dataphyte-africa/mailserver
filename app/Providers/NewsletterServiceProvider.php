<?php

namespace App\Providers;

use App\Models\SubscriberGroup;
use App\Models\SubscriberSubGroup;
use App\Services\Newsletter\CollectionRegistry;
use App\Services\Newsletter\CuratedRssStoriesService;
use App\Services\Newsletter\SubscriptionFormService;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Form;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Collection as StatamicCollection;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Events\EntrySaving;
use Statamic\Events\FormSaved;
use Statamic\Statamic;

class NewsletterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\App\Services\Newsletter\NewsletterEntryProduct::class);
    }

    public function boot(): void
    {
        $this->registerMorphMap();
        $this->registerEmailViewComposer();
        $this->registerFormConfig();
        $this->registerFormSyncListener();
        $this->registerEntryFeedSyncListener();
        $this->registerNewsletterProductColumn();
        $this->registerCpNav();
        $this->registerRoutes();
        $this->registerCpStyles();
    }

    protected function registerNewsletterProductColumn(): void
    {
        $handles = app(CollectionRegistry::class)->handles();

        StatamicCollection::computed($handles, 'newsletter_product_label', function ($entry) {
            return app(\App\Services\Newsletter\NewsletterEntryProduct::class)
                ->find($entry->collectionHandle(), $entry->blueprint()?->handle())?->name ?? 'Unmapped';
        });

        Event::listen(EntryBlueprintFound::class, function (EntryBlueprintFound $event) use ($handles): void {
            $namespace = $event->blueprint->namespace();
            if (! str_starts_with((string) $namespace, 'collections.')) {
                return;
            }

            $collection = substr($namespace, strlen('collections.'));
            if (! in_array($collection, $handles, true)) {
                return;
            }

            $event->blueprint->ensureField('newsletter_product_label', [
                'type' => 'text',
                'display' => 'Product',
                'listable' => true,
                'visibility' => 'hidden',
            ], 'main');
            $event->blueprint->ensureField('hero_image_override_url', [
                'type' => 'text',
                'display' => 'One-time Hero Image URL',
                'instructions' => 'Upload a replacement above, or enter an HTTPS image URL for this issue only.',
            ], 'main');
        });
    }

    /**
     * Register short morph aliases so campaign_audiences.targetable_type
     * stores 'subscriber_group' / 'subscriber_sub_group' instead of full class paths.
     */
    /**
     * Inject $newsletterSettings into every emails.* Blade template.
     *
     * The GlobalSet is fetched once per process and cached for 1 hour so
     * bulk campaign sends (thousands of emails) pay the DB cost only once.
     */
    protected function registerEmailViewComposer(): void
    {
        View::composer('emails.*', function ($view) {
            $settings = cache()->remember('newsletter_settings', 3600, function () {
                $set = GlobalSet::findByHandle('newsletter_settings');

                if (! $set) {
                    return [];
                }

                $data = $set->inDefaultSite()?->data() ?? collect();

                return $data->toArray();
            });

            $view->with('newsletterSettings', $settings);
        });
    }

    protected function registerMorphMap(): void
    {
        Relation::morphMap([
            'subscriber_group'     => SubscriberGroup::class,
            'subscriber_sub_group' => SubscriberSubGroup::class,
        ]);
    }

    protected function registerFormConfig(): void
    {
        $registry = app(CollectionRegistry::class);
        $groupOptions = $registry->groupOptions();

        Form::appendConfigFields('*', 'Newsletter', [
            'newsletter_group' => [
                'type' => 'select',
                'display' => 'Subscriber Group',
                'instructions' => 'Link this form to the subscriber group that should receive submissions. The collection is derived from the group.',
                'options' => $groupOptions,
            ],
            'newsletter_endpoint' => [
                'type' => 'text',
                'display' => 'Public Endpoint Slug',
                'instructions' => 'Optional public slug for schema/submit endpoints. Defaults to the form handle.',
            ],
            'newsletter_preference_field' => [
                'type' => 'text',
                'display' => 'Preference Field Handle',
                'instructions' => 'The form field handle whose options should become subscriber sub-groups.',
            ],
            'newsletter_submission_mode' => [
                'type' => 'select',
                'display' => 'Submission Mode',
                'instructions' => 'Use "subscription" for newsletter signup forms and "application" for campaign/application intake forms.',
                'default' => 'subscription',
                'options' => [
                    'subscription' => 'Subscription',
                    'application' => 'Application',
                ],
            ],
            'newsletter_target_sub_group_slug' => [
                'type' => 'text',
                'display' => 'Target Sub-group Slug',
                'instructions' => 'For application forms, the applicant subgroup slug that submissions should be attached to.',
            ],
            'newsletter_target_sub_group_name' => [
                'type' => 'text',
                'display' => 'Target Sub-group Name',
                'instructions' => 'Optional human-readable subgroup name used when creating the target subgroup.',
            ],
            'newsletter_turnstile_field' => [
                'type' => 'text',
                'display' => 'Turnstile Field Handle',
                'instructions' => 'Optional field handle used to receive the Cloudflare Turnstile token.',
            ],
            'newsletter_confirmation_summary_fields' => [
                'type' => 'textarea',
                'display' => 'Confirmation Summary Fields',
                'instructions' => 'Comma-separated field handles to show back to the applicant in the confirmation email.',
            ],
            'newsletter_closed_at' => [
                'type' => 'text',
                'display' => 'Submission Deadline',
                'instructions' => 'Optional close-off datetime, for example 2026-07-21 23:59:00.',
            ],
            'newsletter_closed_message' => [
                'type' => 'textarea',
                'display' => 'Closed Message',
                'instructions' => 'Message returned when submissions are closed.',
            ],
            'newsletter_ineligible_message' => [
                'type' => 'textarea',
                'display' => 'Ineligible Message',
                'instructions' => 'Message returned when the applicant fails the residency gate.',
            ],
            'newsletter_privacy_url' => [
                'type' => 'text',
                'display' => 'Privacy Policy URL',
                'instructions' => 'Returned with the schema so destination websites can link to the privacy policy.',
            ],
            'newsletter_logo_url' => [
                'type' => 'text',
                'display' => 'Confirmation Email Logo URL',
                'instructions' => 'Optional logo URL used in subscription confirmation emails.',
            ],
            'newsletter_brand_color' => [
                'type' => 'text',
                'display' => 'Confirmation Brand Color',
                'instructions' => 'Optional hex color used for the subscription email header, for example #3d405b.',
            ],
            'newsletter_success_message' => [
                'type' => 'text',
                'display' => 'Success Message',
                'instructions' => 'Returned by the subscribe endpoint after a successful submission.',
            ],
            'newsletter_send_confirmation_email' => [
                'type' => 'toggle',
                'display' => 'Send Confirmation Email',
                'instructions' => 'Send an email after a new subscription or resubscription.',
                'default' => false,
            ],
            'newsletter_send_update_email' => [
                'type' => 'toggle',
                'display' => 'Send Update Email',
                'instructions' => 'Also send an email when an existing subscriber updates their details or preferences.',
                'default' => false,
            ],
            'newsletter_confirmation_subject' => [
                'type' => 'text',
                'display' => 'Confirmation Email Subject',
                'instructions' => 'Optional subject for first-time subscriptions. Defaults to a collection-aware welcome subject.',
            ],
            'newsletter_resubscribe_subject' => [
                'type' => 'text',
                'display' => 'Resubscribe Email Subject',
                'instructions' => 'Optional subject for resubscribe emails. Falls back to the confirmation subject when blank.',
            ],
            'newsletter_confirmation_body' => [
                'type' => 'textarea',
                'display' => 'Confirmation Email Body',
                'instructions' => 'Optional plain-text body for first-time subscriptions. Supports {{first_name}}, {{last_name}}, {{full_name}}, and {{email}}.',
            ],
            'newsletter_resubscribe_body' => [
                'type' => 'textarea',
                'display' => 'Resubscribe Email Body',
                'instructions' => 'Optional plain-text body for resubscribe emails. Falls back to the confirmation body when blank.',
            ],
        ]);
    }

    protected function registerFormSyncListener(): void
    {
        Event::listen(FormSaved::class, function (FormSaved $event) {
            app(SubscriptionFormService::class)->syncManagedSubGroups($event->form);
        });
    }

    protected function registerEntryFeedSyncListener(): void
    {
        Event::listen(EntrySaving::class, function (EntrySaving $event) {
            app(CuratedRssStoriesService::class)->syncEntry($event->entry);
        });
    }

    protected function registerCpNav(): void
    {
        Nav::extend(function ($nav) {
            $operator = \Statamic\Facades\User::current();
            $scope = app(\App\Services\Platform\CpOperatorScope::class);
            if ($operator && ! $scope->isSuper($operator) && $scope->availableOrganisations($operator)->count() > 1) {
                $active = $scope->availableOrganisations($operator)->firstWhere('id', $scope->activeOrganisationId($operator));
                $nav->content('Working in: '.($active?->name ?? 'Organisation'))
                    ->section('Settings')
                    ->url(cp_route('newsletter.organisation-context.index'))
                    ->icon('earth');
            }

            if (! \Statamic\Facades\User::current()?->isSuper()) {
                $nav->content('Create Newsletter')
                    ->section('Newsletter')
                    ->url(cp_route('newsletter.entries.create'))
                    ->icon('add-circle');

                $nav->content('All Newsletters')
                    ->section('Newsletter')
                    ->url(cp_route('newsletter.entries.index'))
                    ->icon('collections');
            }

            $nav->content('Campaigns')
                ->section('Newsletter')
                ->url(cp_route('newsletter.campaigns.index'))
                ->icon('mail-send-email-attachment-document');

            $nav->content('Analytics')
                ->section('Newsletter')
                ->url(cp_route('newsletter.analytics.index'))
                ->icon('chart-monitoring-indicator');

            $nav->content('Subscribers')
                ->section('Newsletter')
                ->url(cp_route('newsletter.subscribers.index'))
                ->icon('users');

            $nav->content('Groups')
                ->section('Newsletter')
                ->url(cp_route('newsletter.groups.index'))
                ->icon('groups');

            $nav->content('Engagement Ratings')
                ->section('Newsletter')
                ->url(cp_route('newsletter.engagement.index'))
                ->icon('charts-donut-graph');
        });
    }

    protected function registerCpStyles(): void
    {
        $path = public_path('vendor/dataphyte/mailserver/css/cp.css');
        Statamic::style('dataphyte/mailserver', 'cp.css?id='.filemtime($path));
    }

    protected function registerRoutes(): void
    {
        Statamic::pushCpRoutes(function () {
            \Route::prefix('newsletter/organisation-context')->name('newsletter.organisation-context.')->group(function () {
                \Route::get('/', [\App\Http\Controllers\CP\Platform\ActiveOrganisationController::class, 'index'])->name('index');
                \Route::post('/', [\App\Http\Controllers\CP\Platform\ActiveOrganisationController::class, 'update'])->name('update');
            });

            \Route::name('newsletter.')->prefix('newsletter')->middleware(\App\Http\Middleware\EnforceCpOwnership::class)->group(function () {

                \Route::get('/create', [\App\Http\Controllers\CP\Newsletter\NewsletterEntryController::class, 'create'])->name('entries.create');
                \Route::get('/all', [\App\Http\Controllers\CP\Newsletter\NewsletterEntryController::class, 'index'])->name('entries.index');

                // Subscribers
                \Route::prefix('subscribers')->name('subscribers.')->group(function () {
                    \Route::get('/',              [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'index'])->name('index');
                    \Route::get('/create',        [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'create'])->name('create');
                    \Route::post('/',             [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'store'])->name('store');
                    \Route::post('/{subscriber}/resend-confirmation', [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'resendConfirmation'])->name('resend-confirmation');
                    \Route::get('/{subscriber}',  [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'show'])->name('show');
                    \Route::get('/{subscriber}/edit', [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'edit'])->name('edit');
                    \Route::put('/{subscriber}',  [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'update'])->name('update');
                    \Route::delete('/{subscriber}', [\App\Http\Controllers\CP\Newsletter\SubscriberController::class, 'destroy'])->name('destroy');

                    // Import / Export
                    \Route::get('/import/form',   [\App\Http\Controllers\CP\Newsletter\ImportController::class, 'form'])->name('import.form');
                    \Route::post('/import',       [\App\Http\Controllers\CP\Newsletter\ImportController::class, 'import'])->name('import');
                    \Route::get('/import/{importId}', [\App\Http\Controllers\CP\Newsletter\ImportController::class, 'status'])->name('import.status');
                    \Route::get('/export/csv',    [\App\Http\Controllers\CP\Newsletter\ImportController::class, 'export'])->name('export');
                });

                // Analytics
                \Route::prefix('analytics')->name('analytics.')->group(function () {
                    \Route::get('/',                     [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'index'])->name('index');
                    \Route::get('/performance', \App\Http\Controllers\CP\Newsletter\NewsletterPerformanceReportController::class)->name('performance');
                    \Route::get('/webhooks',             [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'webhooks'])->name('webhooks');
                    \Route::get('/campaign/{campaign}',  [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'campaign'])->name('campaign');
                    \Route::get('/campaign/{campaign}/status', [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'campaignStatus'])->name('campaign.status');
                    \Route::get('/campaign/{campaign}/export-summary', [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'exportSummary'])->name('campaign.export-summary');
                    \Route::get('/campaign/{campaign}/export-top-links', [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'exportTopLinks'])->name('campaign.export-top-links');
                    \Route::get('/campaign/{campaign}/export-open-timing', [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'exportOpenTiming'])->name('campaign.export-open-timing');
                    \Route::get('/campaign/{campaign}/export-failures', [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'exportFailures'])->name('campaign.export-failures');
                    \Route::post('/campaign/{campaign}/sync', [\App\Http\Controllers\CP\Newsletter\AnalyticsController::class, 'syncCampaign'])->name('campaign.sync');
                });

                // Campaigns
                \Route::prefix('campaigns')->name('campaigns.')->group(function () {
                    \Route::get('/',                 [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'index'])->name('index');
                    \Route::get('/create',           [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'create'])->name('create');
                    \Route::post('/',                [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'store'])->name('store');
                    \Route::get('/{campaign}/assign-product', [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'assignProductForm'])->name('assign-product');
                    \Route::post('/{campaign}/assign-product', [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'assignProduct'])->name('assign-product.store');
                    \Route::get('/{campaign}',       [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'show'])->name('show');
                    \Route::get('/{campaign}/edit',  [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'edit'])->name('edit');
                    \Route::put('/{campaign}',       [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'update'])->name('update');
                    \Route::delete('/{campaign}',    [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'destroy'])->name('destroy');
                    \Route::post('/{campaign}/send',       [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'send'])->name('send');
                    \Route::post('/{campaign}/request-changes', [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'requestChanges'])->name('request-changes');
                    \Route::post('/{campaign}/approve',    [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'approve'])->name('approve');
                    \Route::post('/{campaign}/retry-failed', [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'retryFailed'])->name('retry-failed');
                    \Route::post('/{campaign}/cancel',     [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'cancel'])->name('cancel');
                    \Route::post('/{campaign}/reset',      [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'resetToDraft'])->name('reset');
                    \Route::post('/{campaign}/test-send',  [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'testSend'])->name('test-send');
                    \Route::get('/{campaign}/preview',     [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'preview'])->name('preview');
                    \Route::get('/{campaign}/export-sends', [\App\Http\Controllers\CP\Newsletter\CampaignController::class, 'exportSends'])->name('export-sends');
                });

                // GDPR
                \Route::prefix('subscribers/{subscriber}/gdpr')->name('subscribers.gdpr.')->group(function () {
                    \Route::get('/export',    [\App\Http\Controllers\CP\Newsletter\GdprController::class, 'export'])->name('export');
                    \Route::get('/erase',     [\App\Http\Controllers\CP\Newsletter\GdprController::class, 'eraseForm'])->name('erase-form');
                    \Route::delete('/erase',  [\App\Http\Controllers\CP\Newsletter\GdprController::class, 'erase'])->name('erase');
                });

                // Engagement ratings
                \Route::get('/engagement', [\App\Http\Controllers\CP\Newsletter\EngagementRatingController::class, 'index'])->name('engagement.index');
                \Route::put('/engagement/{organisation}', [\App\Http\Controllers\CP\Newsletter\EngagementRatingController::class, 'update'])->name('engagement.update');
                \Route::post('/engagement/{organisation}/recalculate', [\App\Http\Controllers\CP\Newsletter\EngagementRatingController::class, 'recalculate'])->name('engagement.recalculate');

                // Groups
                \Route::prefix('groups')->name('groups.')->group(function () {
                    \Route::get('/',           [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'index'])->name('index');
                    \Route::get('/create',     [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'create'])->name('create');
                    \Route::post('/',          [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'store'])->name('store');
                    \Route::get('/{group}/edit',[\App\Http\Controllers\CP\Newsletter\GroupController::class, 'edit'])->name('edit');
                    \Route::put('/{group}',    [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'update'])->name('update');
                    \Route::post('/{group}/members', [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'addMember'])->name('members.store');
                    \Route::post('/{group}/members/import', [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'importMembers'])->name('members.import');
                    \Route::delete('/{group}/members/{member}', [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'removeMember'])->name('members.destroy');
                    \Route::post('/{group}/archive', [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'archive'])->name('archive');
                    \Route::post('/{group}/restore', [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'restore'])->name('restore');
                    \Route::delete('/{group}', [\App\Http\Controllers\CP\Newsletter\GroupController::class, 'destroy'])->name('destroy');

                    // Sub-groups (nested under a group)
                    \Route::post('/{group}/sub-groups',              [\App\Http\Controllers\CP\Newsletter\SubGroupController::class, 'store'])->name('sub-groups.store');
                    \Route::put('/{group}/sub-groups/{subGroup}',    [\App\Http\Controllers\CP\Newsletter\SubGroupController::class, 'update'])->name('sub-groups.update');
                    \Route::post('/{group}/sub-groups/{subGroup}/archive', [\App\Http\Controllers\CP\Newsletter\SubGroupController::class, 'archive'])->name('sub-groups.archive');
                    \Route::post('/{group}/sub-groups/{subGroup}/restore', [\App\Http\Controllers\CP\Newsletter\SubGroupController::class, 'restore'])->name('sub-groups.restore');
                    \Route::delete('/{group}/sub-groups/{subGroup}', [\App\Http\Controllers\CP\Newsletter\SubGroupController::class, 'destroy'])->name('sub-groups.destroy');
                });
            });
        });
    }
}
