<?php

namespace App\Http\Controllers\Public;

use App\Services\Forms\ApplicationWindow;
use App\Services\Forms\HostedFormFunnel;
use App\Services\Forms\ProductFormService;
use App\Services\Forms\ProductFormSubscriptionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class ProductFormPageController
{
    public function __construct(
        private readonly ProductFormService $forms,
    ) {}

    public function show(string $form, ProductFormSubscriptionService $subscriptions, ApplicationWindow $window, HostedFormFunnel $funnel): View|Response
    {
        $resolved = $this->forms->resolvePublishedForm($form);

        abort_unless($resolved?->isPublished(), 404);

        if ($resolved->mode !== 'subscription' && ! $window->isOpen(
            (bool) ($resolved->settings['accepting_submissions'] ?? true),
            $resolved->settings['closes_at'] ?? null,
        )) {
            $organisation = $resolved->organisation;

            return view('forms.public.closed', [
                'title' => $resolved->name,
                'brandName' => $organisation?->name ?? 'Dataphyte Foundation',
                'logoUrl' => $organisation?->logo_path ? Storage::disk('public')->url($organisation->logo_path) : null,
                'closesAt' => $window->closesAt($resolved->settings['closes_at'] ?? null),
            ]);
        }

        $collection = $resolved->organisation?->primary_collection_handle;
        $brandedSubscription = $resolved->mode === 'subscription'
            && in_array([$resolved->slug, $collection], [
                ['foundation-subscribe', 'foundation_newsletters'],
                ['academy-subscribe', 'academy_newsletters'],
                ['insight-subscribe', 'insight_newsletters'],
                ['policy-point-subscribe', 'policy_point_newsletters'],
            ], true);
        $view = $brandedSubscription
                ? 'forms.public.foundation-subscription'
                : 'forms.public.show';

        return response()->view($view, [
            'visitToken' => request()->isMethod('GET') ? $funnel->view($resolved) : null,
            'form' => $resolved->loadMissing(['product.organisation']),
            'profilePending' => $resolved->mode === 'subscription'
                && (int) (request()->session()->get('subscription_profile_completion.form_id') ?? 0) === (int) $resolved->getKey(),
            'hostedPageUrl' => $this->forms->hostedPageUrl($resolved),
            'schemaUrl' => $this->forms->schemaUrl($resolved),
            'submitUrl' => $this->forms->submitUrl($resolved),
            'publicPreferences' => $resolved->mode === 'subscription'
                ? $subscriptions->approvedPreferences($resolved) : collect(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function start(string $form, Request $request, HostedFormFunnel $funnel): Response
    {
        $resolved = $this->forms->resolvePublishedForm($form);
        abort_unless($resolved, 404);
        $funnel->start($resolved, $request->input('_hosted_visit'));

        return response()->noContent();
    }

    public function schema(string $form): JsonResponse
    {
        $resolved = $this->forms->resolvePublishedForm($form);

        abort_unless($resolved?->isPublished(), 404);

        return response()->json($this->forms->publicSchema($resolved));
    }
}
