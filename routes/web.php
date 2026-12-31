<?php

use App\Http\Controllers\CP\Platform\TeamAudienceMembershipController;
use App\Http\Controllers\CP\Platform\TeamProductController;
use App\Http\Controllers\Public\ElectionLocationController;
use App\Http\Controllers\Public\FocalPointApplicationController;
use App\Http\Controllers\Public\MailClickTrackingController;
use App\Http\Controllers\Public\NewsletterArchiveController;
use App\Http\Controllers\Public\ObserverApplicationPageController;
use App\Http\Controllers\Public\ObserverViolationReportController;
use App\Http\Controllers\Public\ObserverViolationTestPageController;
use App\Http\Controllers\Public\OsunPollingUnitController;
use App\Http\Controllers\Public\PreferencesController;
use App\Http\Controllers\Public\SubscriptionFormController;
use App\Http\Controllers\Public\TorSigningController;
use App\Http\Controllers\Public\UnsubscribeController;
use App\Http\Controllers\Public\WebhookController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Statamic\Contracts\Auth\UserRepository;
use Statamic\Facades\GlobalSet;

/*
|--------------------------------------------------------------------------
| Landing page
|--------------------------------------------------------------------------
*/
Route::middleware([\App\Http\Middleware\OrganisationTeamEnabled::class, 'auth'])->group(function () {
    Route::get('/organisation-team', [\App\Http\Controllers\CP\Platform\OrganisationTeamController::class, 'workspace'])->name('team.workspace');
    Route::prefix('organisation-team/products/{product}')->group(function () {
        Route::get('/', [TeamProductController::class, 'show'])->name('team.product');
        Route::get('/entries/{entry}', [TeamProductController::class, 'entry'])->whereUuid('entry')->name('team.entry');
        Route::patch('/entries/{entry}/title', [TeamProductController::class, 'updateIssue'])->whereUuid('entry')->name('team.entry.title');
        Route::post('/entries', [TeamProductController::class, 'createIssue'])->name('team.entry.create');
        Route::get('/import-docx', [\App\Http\Controllers\CP\Platform\NewsletterDocxImportController::class, 'form'])->name('team.entry.import.form');
        Route::post('/import-docx', [\App\Http\Controllers\CP\Platform\NewsletterDocxImportController::class, 'store'])
            ->middleware('throttle:5,1')->name('team.entry.import.store');
        Route::post('/entries/{entry}/publish', [TeamProductController::class, 'updateIssue'])->whereUuid('entry')->name('team.entry.publish');
        Route::post('/campaigns', [\App\Http\Controllers\CP\Platform\EditorCampaignController::class, 'draft'])->name('team.campaign.draft');
        Route::post('/campaigns/{record}/delivery', [\App\Http\Controllers\CP\Platform\EditorCampaignController::class, 'deliver'])
            ->whereNumber('record')->name('team.campaign.delivery');
        Route::post('/banner-overrides', [\App\Http\Controllers\CP\Platform\ProductBannerController::class, 'teamOverride'])
            ->middleware('throttle:20,1')->name('team.assets.upload');
        Route::patch('/campaigns/{record}/subject', [TeamProductController::class, 'update'])->whereNumber('record')->name('team.campaign.subject');
        Route::get('/audiences/{audience}/members', [TeamAudienceMembershipController::class, 'index'])
            ->whereNumber('audience')->name('team.members.index');
        Route::delete('/audiences/{audience}/members/{membership}', [TeamAudienceMembershipController::class, 'destroy'])
            ->whereNumber(['audience', 'membership'])->name('team.members.destroy');
        Route::patch('/audiences/{record}/description', [TeamProductController::class, 'update'])->whereNumber('record')->name('team.audience.description');
        Route::patch('/forms/{record}/headline', [TeamProductController::class, 'update'])->whereNumber('record')->name('team.form.headline');
    });
    Route::post('/organisation-team/accept', [\App\Http\Controllers\CP\Platform\OrganisationTeamController::class, 'accept'])
        ->middleware('throttle:10,1')->name('team.accept');
});

Route::redirect('/login', '/')->name('login');
Route::redirect('/cp/auth/login', '/');

Route::get('/tracking/click/{payload}', MailClickTrackingController::class)
    ->where('payload', '[A-Za-z0-9_-]+')
    ->middleware('throttle:120,1')
    ->name('mail-tracking.click');

Route::prefix('tor')->name('tor.public.')->group(function () {
    Route::get('/{torFlow}/access', [TorSigningController::class, 'access'])->whereNumber('torFlow')->name('access');
    Route::post('/{torFlow}/access', [TorSigningController::class, 'requestAccess'])->whereNumber('torFlow')->middleware('throttle:5,10')->name('access.request');
    Route::get('/sign/{token}', [TorSigningController::class, 'show'])->middleware('throttle:60,1')->name('show');
    Route::get('/sign/{token}/banks', [TorSigningController::class, 'banks'])->middleware('throttle:30,1')->name('banks');
    Route::post('/sign/{token}/resolve-bank-account', [TorSigningController::class, 'resolveBankAccount'])->middleware('throttle:10,1')->name('resolve-bank-account');
    Route::post('/sign/{token}', [TorSigningController::class, 'sign'])->middleware('throttle:10,1')->name('sign');
    Route::get('/sign/{token}/download', [TorSigningController::class, 'download'])->middleware('throttle:30,1')->name('download');
});

Route::get('/', function () {
    // If already authenticated in Statamic CP, send straight to CP
    if (app(UserRepository::class)->current()) {
        return redirect('/cp');
    }

    // Fetch site logo from the newsletter_settings GlobalSet (editor-controlled)
    $siteLogo = null;
    try {
        $gs = GlobalSet::findByHandle('newsletter_settings');
        if ($gs) {
            $raw = $gs->inDefaultSite()?->data()?->get('site_logo');
            if ($raw) {
                $siteLogo = is_string($raw)
                    ? asset('storage/'.ltrim($raw, '/'))
                    : (method_exists($raw, 'url') ? $raw->url() : null);
            }
        }
    } catch (Throwable) {
        // GlobalSet not yet scaffolded — silent fallback
    }

    return view('landing.index', compact('siteLogo'));
})->name('landing');

Route::prefix('applications/call-for-state-coordinators')->name('focal-points.applications.')->group(function () {
    Route::get('/', [FocalPointApplicationController::class, 'show'])->name('show');
    Route::post('/', [FocalPointApplicationController::class, 'store'])
        ->middleware('throttle:10,1')->name('store');
    Route::post('/drafts/step', [FocalPointApplicationController::class, 'saveDraftStep'])
        ->middleware('throttle:60,1')->name('drafts.step');
    Route::post('/drafts/lookup', [FocalPointApplicationController::class, 'lookupDraft'])
        ->middleware('throttle:10,1')->name('drafts.lookup');
    Route::post('/email-verification/request', [FocalPointApplicationController::class, 'requestEmailVerification'])
        ->middleware('throttle:5,10')->name('email-verification.request');
    Route::post('/email-verification/confirm', [FocalPointApplicationController::class, 'confirmEmailVerification'])
        ->middleware('throttle:10,10')->name('email-verification.confirm');
    Route::post('/drafts/resume', [FocalPointApplicationController::class, 'requestResume'])
        ->middleware('throttle:5,1')->name('drafts.resume.request');
    Route::get('/drafts/{uuid}/resume/{token}', [FocalPointApplicationController::class, 'resume'])
        ->middleware('throttle:10,1')->name('drafts.resume');
    Route::post('/drafts/{uuid}/resume/{token}', [FocalPointApplicationController::class, 'consumeResume'])
        ->middleware('throttle:10,1')->name('drafts.resume.consume');
    Route::get('/drafts/status', [FocalPointApplicationController::class, 'draftStatus'])
        ->middleware('throttle:60,1')->name('drafts.status');
    Route::get('/locations/states', [FocalPointApplicationController::class, 'states'])
        ->middleware('throttle:60,1')->name('locations.states');
    Route::get('/locations/states/{state}/lgas', [FocalPointApplicationController::class, 'lgas'])
        ->whereNumber('state')->middleware('throttle:60,1')->name('locations.lgas');
    Route::get('/locations/states/{state}/lgas/{lga}/wards', [FocalPointApplicationController::class, 'wards'])
        ->whereNumber('state')->whereNumber('lga')->middleware('throttle:60,1')->name('locations.wards');
});

Route::get('applications/2027-state-focal-points', fn () => redirect()->route('focal-points.applications.show', [], 301));
Route::get('applications/2027-state-focal-points/locations/states', fn () => redirect()->route('focal-points.applications.locations.states', [], 301));
Route::get('applications/2027-state-focal-points/locations/states/{state}/lgas', fn (int $state) => redirect()->route('focal-points.applications.locations.lgas', compact('state'), 301))
    ->whereNumber('state');
Route::get('applications/2027-state-focal-points/locations/states/{state}/lgas/{lga}/wards', fn (int $state, int $lga) => redirect()->route('focal-points.applications.locations.wards', compact('state', 'lga'), 301))
    ->whereNumber('state')->whereNumber('lga');

/*
|--------------------------------------------------------------------------
| Newsletter Public Routes
|--------------------------------------------------------------------------
*/

// Unsubscribe — signed URL, no auth required
Route::get('/newsletter-archive/issues/{campaign}', [NewsletterArchiveController::class, 'show'])
    ->whereNumber('campaign')->name('newsletter.archive.show');
Route::get('/newsletter-test/{campaign}/preview', [NewsletterArchiveController::class, 'testPreview'])
    ->whereNumber('campaign')->name('newsletter.test.preview');
Route::get('/newsletter-test/{campaign}/{action}', [NewsletterArchiveController::class, 'testAction'])
    ->whereNumber('campaign')->whereIn('action', ['preferences', 'unsubscribe'])->name('newsletter.test.action');
Route::get('/newsletter-archive/{organisation}/{collection}/{product?}', [NewsletterArchiveController::class, 'index'])
    ->whereNumber('organisation')->whereNumber('product')->name('newsletter.archive.index');

Route::get('/unsubscribe/{token}', [UnsubscribeController::class, 'show'])
    ->name('newsletter.unsubscribe.show');

Route::post('/unsubscribe/{token}', [UnsubscribeController::class, 'process'])
    ->name('newsletter.unsubscribe.process');

// Preference center — signed URL, no auth required
Route::get('/preferences/{token}', [PreferencesController::class, 'show'])
    ->name('newsletter.preferences.show');

Route::post('/preferences/{token}', [PreferencesController::class, 'update'])
    ->name('newsletter.preferences.update');

// Public newsletter form schema + submit endpoints.
Route::get('/subscribe/{form}', [ObserverApplicationPageController::class, 'show'])
    ->name('newsletter.forms.show');

Route::get('/subscribe/{form}/schema', [SubscriptionFormController::class, 'schema'])
    ->name('newsletter.forms.schema');

Route::get('/subscribe/{form}/locations/states', [ElectionLocationController::class, 'states'])
    ->middleware('throttle:60,1')
    ->name('newsletter.forms.locations.states');

Route::get('/subscribe/{form}/locations/states/{state}/lgas', [ElectionLocationController::class, 'lgas'])
    ->middleware('throttle:60,1')
    ->name('newsletter.forms.locations.lgas');

Route::get('/subscribe/{form}/locations/lgas/{lga}/wards', [ElectionLocationController::class, 'wards'])
    ->middleware('throttle:60,1')
    ->name('newsletter.forms.locations.wards');

Route::post('/subscribe/{form}', [SubscriptionFormController::class, 'submit'])
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->middleware('throttle:10,1')
    ->name('newsletter.forms.submit');

Route::prefix('observer-violations')->name('observer-violations.')->group(function () {
    Route::get('/', ObserverViolationTestPageController::class)->name('index');
    Route::get('/test', ObserverViolationTestPageController::class)->name('test');

    Route::get('/osun/lgas', [OsunPollingUnitController::class, 'lgas'])
        ->middleware('throttle:60,1')->name('locations.lgas');
    Route::get('/osun/wards', [OsunPollingUnitController::class, 'wards'])
        ->middleware('throttle:60,1')->name('locations.wards');
    Route::get('/osun/polling-units', [OsunPollingUnitController::class, 'pollingUnits'])
        ->middleware('throttle:60,1')->name('locations.polling-units');

    Route::post('/reports', [ObserverViolationReportController::class, 'store'])
        ->withoutMiddleware([VerifyCsrfToken::class])
        ->middleware('throttle:10,1')->name('reports.store');
});

// Elastic Email webhook endpoints — public, no CSRF.
// Some provider configurations send real webhook events as GET query params,
// while validator checks may hit the URL with an empty GET request.
// Keep the legacy /api path alive because earlier docs pointed there.
foreach (['/webhooks/elastic-email', '/api/webhooks/elastic-email'] as $path) {
    $route = Route::match(['get', 'post'], $path, [WebhookController::class, 'receive'])
        ->withoutMiddleware([VerifyCsrfToken::class]);

    if ($path === '/webhooks/elastic-email') {
        $route->name('newsletter.webhook.elastic-email');
    }
}
