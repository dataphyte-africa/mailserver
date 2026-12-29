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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class NewsletterSetupController
{
    public function __construct(private readonly CpOperatorScope $scope) {}

    public function createOrganisation(Request $request): View
    {
        abort_unless($this->scope->isSuper($request->user()), 403);

        return view('platform.cp.newsletter-setup.create-organisation');
    }

    public function storeOrganisation(Request $request): RedirectResponse
    {
        abort_unless($this->scope->isSuper($request->user()), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:160']]);
        $name = trim($data['name']);
        $slug = Str::slug($name);
        if ($slug === '' || strlen($slug) > 255) {
            throw ValidationException::withMessages(['name' => 'Choose a name that can be used in a newsletter address.']);
        }
        $collection = collect(array_keys(config('newsletter.collections', [])))
            ->first(fn ($handle) => Str::slug($handle) === $slug);
        $organisation = Organisation::firstOrCreate(['slug' => $slug], [
            'name' => $name, 'status' => 'active', 'primary_collection_handle' => $collection,
            'default_from_name' => $collection ? config("newsletter.collections.{$collection}.from_name") : $name,
            'default_reply_to' => $collection ? config("newsletter.collections.{$collection}.reply_to") : null,
        ]);
        if ($organisation->name !== $name || $organisation->status !== 'active') {
            throw ValidationException::withMessages(['name' => 'This organisation name is already in use.']);
        }

        return redirect(cp_route('newsletter-setup.show', $organisation));
    }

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
