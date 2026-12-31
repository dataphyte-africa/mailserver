<?php

namespace App\Http\Controllers\CP\Platform;

use App\Models\Product;
use App\Services\Newsletter\DocxIssueExtractor;
use App\Services\Newsletter\NewsletterEntryProduct;
use App\Services\Newsletter\NewsletterProductSetup;
use App\Services\Platform\CpOperatorScope;
use App\Services\Platform\TeamProductAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Throwable;

class NewsletterDocxImportController
{
    public function createAvailability(Request $request, NewsletterEntryProduct $owners, CpOperatorScope $scope, TeamProductAccess $access)
    {
        $data = $request->validate(['collection' => ['required', 'string'], 'blueprint' => ['required', 'string']]);
        $product = $owners->find($data['collection'], $data['blueprint']);
        abort_unless($product, 404);
        $this->authorizeImport($request, $product, $scope, $access);

        return response()->json(['product' => $product->name, 'url' => cp_route('newsletter-docx.create-store')]);
    }

    public function storeFromCreate(Request $request, NewsletterEntryProduct $owners, CpOperatorScope $scope,
        TeamProductAccess $access, NewsletterProductSetup $setup, DocxIssueExtractor $extractor)
    {
        $data = $request->validate(['collection' => ['required', 'string'], 'blueprint' => ['required', 'string']]);
        $product = $owners->find($data['collection'], $data['blueprint']);
        abort_unless($product, 404);
        $redirect = $this->store($request, $product, $scope, $access, $setup, $extractor, $owners);

        return response()->json(['redirect' => $redirect->getTargetUrl()]);
    }

    public function index(Request $request, CpOperatorScope $scope)
    {
        $managerOrganisationId = $scope->managerOrganisationId($request->user());
        abort_unless($scope->isSuper($request->user()) || $managerOrganisationId !== null, 403);
        $products = Product::with('organisation')->where('status', 'active')->where('product_type', 'newsletter')
            ->whereHas('organisation', fn ($query) => $query->where('status', 'active'));
        if (! $scope->isSuper($request->user())) {
            $products->where('organisation_id', $managerOrganisationId);
        }
        $products = $products->orderBy('name')->get();

        return response()->view('platform.cp.newsletter-setup.import-index', compact('products'))->header('Cache-Control', 'no-store');
    }

    public function form(Request $request, Product $product, CpOperatorScope $scope, TeamProductAccess $access)
    {
        $this->authorizeImport($request, $product, $scope, $access);
        $view = $request->routeIs('team.*') ? 'platform.cp.team.import-docx' : 'platform.cp.newsletter-setup.import-docx';

        return response()->view($view, compact('product'))->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, Product $product, CpOperatorScope $scope, TeamProductAccess $access,
        NewsletterProductSetup $setup, DocxIssueExtractor $extractor, NewsletterEntryProduct $owners): RedirectResponse
    {
        $this->authorizeImport($request, $product, $scope, $access);
        $data = $request->validate(['document' => ['required', 'file', 'mimes:docx', 'max:30720']]);
        $issue = $extractor->extract($data['document']->getRealPath());
        $saved = [];
        $disk = null;

        try {
            $id = DB::transaction(function () use ($request, $product, $scope, $access, $setup, $owners, $issue, &$saved, &$disk) {
                $product = Product::with('organisation')->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $this->authorizeImport($request, $product, $scope, $access, true);
                abort_unless($owners->find((string) $product->primary_collection_handle, $product->blueprint_handle)?->is($product), 409);
                $collection = Collection::findByHandle($product->primary_collection_handle);
                abort_unless($collection && $collection->entryBlueprints()->contains(fn ($blueprint) => $blueprint->handle() === $product->blueprint_handle)
                    && ! $collection->structure() && ! $collection->autoGeneratesTitles(), 409);
                $containerHandle = $setup->imageContainer($product->organisation);
                $container = $containerHandle ? AssetContainer::findByHandle($containerHandle) : null;
                if (! $container || $container->diskHandle() !== $containerHandle) {
                    throw ValidationException::withMessages(['document' => 'Provision this organisation\'s isolated image container before importing.']);
                }
                $site = $collection->sites()->first();
                abort_unless($site, 409);
                $blueprint = Blueprint::find("collections.{$product->primary_collection_handle}.{$product->blueprint_handle}");
                $body = $blueprint?->field('content');
                if ($body?->get('type') !== 'bard' || ! $body->get('save_html')) {
                    throw ValidationException::withMessages(['document' => 'This newsletter template needs an HTML Bard body before it can import a DOCX.']);
                }
                if ($product->default_template_family !== 'standard_issue'
                    && ($body->get('container') !== $containerHandle || ! in_array('image', $body->get('buttons') ?? [], true))) {
                    throw ValidationException::withMessages(['document' => 'This newsletter template needs its organisation image container enabled in the body field.']);
                }
                $disk = $containerHandle;
                $html = $issue['html'];
                $folder = 'issue-imports/product-'.$product->id.'/'.Str::uuid();
                foreach ($issue['images'] as $index => $image) {
                    $path = $folder.'/image-'.($index + 1).'.'.$image['extension'];
                    abort_unless(Storage::disk($disk)->put($path, $image['bytes']), 500, 'Could not store an embedded image.');
                    $saved[] = $path;
                    abort_unless($container->makeAsset($path)->save(), 500, 'Could not register an embedded image.');
                    $html = str_replace('__DOCX_IMAGE_'.$index.'__', 'statamic://asset::'.$containerHandle.'::'.$path, $html);
                }
                if ($product->default_template_family === 'standard_issue') {
                    $setup->enableInlineImages($product);
                }
                $entryData = [
                    'title' => $issue['title'], 'subject' => $issue['title'], 'content' => $html,
                    'author' => $request->user()->id(), 'imported_from_docx' => true,
                ];
                if ($template = $blueprint->field('template')?->get('default')) {
                    $entryData['template'] = $template;
                }
                if ($emailTemplate = $blueprint->field('email_template')) {
                    $entryData['email_template'] = $emailTemplate->get('default')
                        ?: array_key_first($emailTemplate->get('options') ?? []);
                }
                if ($blueprint->field('date')?->get('type') === 'date') {
                    $entryData['date'] = now()->toDateString();
                }
                $entry = Entry::make()->collection($collection)->blueprint($product->blueprint_handle)
                    ->locale($site)->slug(Str::slug($issue['title']).'-'.Str::lower(Str::random(12)))
                    ->published(false)->data($entryData);
                abort_if($entry->revisionsEnabled(), 409);
                if ($collection->dated()) {
                    $entry->date(now());
                }
                abort_unless($entry->save(), 409);

                return $entry->id();
            });
        } catch (Throwable $error) {
            if ($disk) {
                Storage::disk($disk)->delete($saved);
            }
            throw $error;
        }

        return $request->routeIs('team.*') || (config('platform.organisation_team_enabled') && ! $scope->isSuper($request->user()))
            ? redirect()->route('team.entry', [$product, $id])->with('success', 'DOCX imported as an unpublished draft. Review all images and links before publishing.')
            : redirect(cp_route('collections.entries.edit', [$product->primary_collection_handle, $id]))
                ->with('success', 'DOCX imported as an unpublished draft. Review all images and links before publishing.');
    }

    private function authorizeImport(Request $request, Product $product, CpOperatorScope $scope,
        TeamProductAccess $access, bool $lock = false): void
    {
        abort_unless($product->status === 'active' && $product->organisation?->status === 'active'
            && $product->product_type === 'newsletter', 403);
        if ($request->routeIs('team.*')) {
            abort_unless($access->allows($access->assignment($request->user(), $product, $lock), 'entries.import'), 403);
            return;
        }
        abort_unless($scope->isSuper($request->user())
            || $scope->managerOrganisationId($request->user()) === (int) $product->organisation_id, 403);
    }
}
