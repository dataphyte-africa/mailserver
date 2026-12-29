<?php

namespace App\Http\Controllers\CP\Platform;

use App\Models\Organisation;
use App\Services\Forms\PrimarySignupForm;
use App\Services\Newsletter\NewsletterBanner;
use App\Services\Newsletter\NewsletterProductSetup;
use App\Services\Platform\CpOperatorScope;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class NewsletterSetupController
{
    public function __construct(private readonly CpOperatorScope $scope) {}

    public function show(Request $request, Organisation $organisation, NewsletterBanner $banner): View
    {
        abort_unless($this->scope->canManageNewsletterSetup($request->user(), $organisation), 403);

        return view('platform.cp.newsletter-setup.show', [
            'organisation' => $organisation,
            'bannerUrl' => $banner->defaultUrl(null, $organisation),
        ]);
    }

    public function store(Request $request, Organisation $organisation, NewsletterProductSetup $setup): RedirectResponse
    {
        abort_unless($this->scope->canManageNewsletterSetup($request->user(), $organisation), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'description' => ['required', 'string', 'max:2000']]);
        $product = $setup->create($organisation, $data['name'], $data['description']);

        return back()->with('success', $product->name.' is ready.')->with('setup_product_id', $product->id);
    }

    public function selectForm(Request $request, Organisation $organisation, PrimarySignupForm $forms): RedirectResponse
    {
        abort_unless($this->scope->canManageNewsletterSetup($request->user(), $organisation), 403);
        $data = $request->validate(['form_id' => ['required', 'integer']]);
        $forms->choose($organisation, (int) $data['form_id']);

        return back()->with('success', 'Primary signup form updated.');
    }
}
