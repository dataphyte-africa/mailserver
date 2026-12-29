<?php

namespace App\Http\Controllers\CP\Platform;

use App\Models\Product;
use App\Services\Newsletter\NewsletterBanner;
use App\Services\Newsletter\NewsletterEntryProduct;
use App\Services\Platform\CpOperatorScope;
use App\Services\Platform\TeamProductAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductBannerController
{
    public function __construct(private readonly CpOperatorScope $scope) {}

    public function index(Request $request): View
    {
        $products = Product::query()->whereKey($this->scope->productIds($request->user()))
            ->where('status', 'active')->with('organisation')->orderBy('name')->get();

        return view('platform.cp.product-banners.index', compact('products'));
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $this->authorizeProduct($request, $product);
        $validated = $request->validate([
            'banner' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:150'],
            'subscribe_banner_upload' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:512'],
            'subscribe_banner_link' => ['sometimes', 'nullable', 'url', 'starts_with:https://', 'max:2048'],
            'remove_subscribe_banner' => ['nullable', 'boolean'],
            'remove_banner' => ['nullable', 'boolean'],
            'past_newsletters_url' => ['nullable', 'url', 'starts_with:https://', 'max:2048'],
        ]);

        $settings = array_intersect_key($validated, array_flip(['past_newsletters_url', 'subscribe_banner_link']));
        if ($request->hasFile('subscribe_banner_upload')) {
            $path = $request->file('subscribe_banner_upload')->store('product-branding/'.$product->id.'/footer', 'public');
            abort_unless($path, 500, 'Could not save the subscription banner.');
            $settings['subscribe_banner_image'] = 'storage/'.$path;
        } elseif ($validated['remove_subscribe_banner'] ?? false) {
            $settings['subscribe_banner_image'] = null;
        }
        $product->fill($settings)->save();

        if ($request->hasFile('banner')) {
            $oldPath = $product->banner_path;
            $product->update(['banner_path' => $request->file('banner')->store('product-branding/'.$product->id, 'public')]);
            if ($oldPath) {
                Storage::disk('public')->delete($oldPath);
            }
        } elseif ($validated['remove_banner'] ?? false) {
            $oldPath = $product->banner_path;
            $product->update(['banner_path' => null]);
            if ($oldPath) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        return back()->with('success', $product->name.' banner saved.');
    }

    public function default(Request $request, NewsletterEntryProduct $entryProduct, NewsletterBanner $banner): JsonResponse
    {
        $input = $request->validate([
            'collection' => ['required', 'string', 'max:100'],
            'blueprint' => ['required', 'string', 'max:100'],
        ]);
        $product = $entryProduct->find($input['collection'], $input['blueprint']);
        abort_unless($product && in_array((int) $product->id, $this->scope->productIds($request->user()), true), 403);
        $product = $product->fresh('organisation');

        return response()->json([
            'url' => $banner->defaultUrl($product, $product->organisation),
            'source' => $product->banner_path ? 'product' : 'organisation',
            'product' => $product->name,
        ]);
    }

    public function uploadOverride(Request $request, NewsletterEntryProduct $entryProduct): JsonResponse
    {
        $input = $request->validate([
            'collection' => ['required', 'string', 'max:100'],
            'blueprint' => ['required', 'string', 'max:100'],
            'banner' => ['required', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:150'],
        ]);
        $product = $entryProduct->find($input['collection'], $input['blueprint']);
        abort_unless($product && in_array((int) $product->id, $this->scope->productIds($request->user()), true), 403);

        return $this->storeOverride($request, $product);
    }

    public function teamOverride(Request $request, Product $product, TeamProductAccess $access): JsonResponse|RedirectResponse
    {
        $response = DB::transaction(function () use ($request, $product, $access) {
            $grant = $access->assignment($request->user(), $product, lock: true);
            abort_unless($access->allows($grant, 'assets.upload_override'), 403);
            $request->validate(['banner' => ['required', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:150']]);

            return $this->storeOverride($request, $product);
        });

        return $request->expectsJson() ? $response : redirect()->route('team.product', $product)
            ->with('team_banner_url', $response->getData()->url);
    }

    private function storeOverride(Request $request, Product $product): JsonResponse
    {
        $file = $request->file('banner');
        $path = $file->storeAs(
            'product-branding/'.$product->id.'/newsletter-overrides',
            Str::uuid().'.'.$file->extension(),
            'public',
        );

        abort_if($path === false, 500);

        return response()->json(['url' => url(Storage::disk('public')->url($path))]);
    }

    private function authorizeProduct(Request $request, Product $product): void
    {
        abort_unless($product->status === 'active'
            && in_array((int) $product->id, $this->scope->productIds($request->user()), true), 403);
    }
}
