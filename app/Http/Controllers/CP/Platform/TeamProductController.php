<?php

namespace App\Http\Controllers\CP\Platform;

use App\Models\EntryModel;
use App\Models\Product;
use App\Services\Platform\TeamProductAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Statamic\Eloquent\Entries\Entry;

class TeamProductController
{
    public function show(Request $request, Product $product, TeamProductAccess $access)
    {
        $grant = $access->assignment($request->user(), $product);
        $entries = $access->allows($grant, 'entries.view')
            ? $access->entries($product)->orderBy('slug')->simplePaginate(25, ['id', 'slug', 'published'], 'entries') : null;
        $campaigns = $access->campaigns($product)->orderBy('id')->simplePaginate(25, ['id', 'name', 'subject', 'status'], 'campaigns');
        $audiences = $access->allows($grant, 'audiences.manage_description')
            ? $access->audiences($product)->orderBy('id')->simplePaginate(25, ['id', 'name', 'description'], 'audiences') : null;
        $forms = $access->allows($grant, 'forms.manage_headline')
            ? $access->forms($product)->orderBy('id')->simplePaginate(25, ['id', 'name', 'headline'], 'forms') : null;
        $uploadBanner = $access->allows($grant, 'assets.upload_override');
        $editSubject = $access->allows($grant, 'campaigns.edit_subject');

        return response()->view('platform.cp.team.product', compact('product', 'entries', 'campaigns', 'audiences', 'forms', 'editSubject', 'uploadBanner'))
            ->header('Cache-Control', 'no-store');
    }

    public function entry(Request $request, Product $product, string $entry, TeamProductAccess $access)
    {
        $grant = $access->assignment($request->user(), $product);
        abort_unless($access->allows($grant, 'entries.view'), 403);
        $record = $access->entries($product)->whereKey($entry)->firstOrFail(['slug', 'data', 'published']);

        $editTitle = ! $record->published && $access->allows($grant, 'entries.edit_title');

        return response()->view('platform.cp.team.entry', compact('product', 'entry', 'record', 'editTitle'))->header('Cache-Control', 'no-store');
    }

    public function title(Request $request, Product $product, string $entry, TeamProductAccess $access): RedirectResponse
    {
        DB::transaction(function () use ($request, $product, $entry, $access) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $grant = $access->assignment($request->user(), $product, lock: true);
            abort_unless($access->allows($grant, 'entries.edit_title'), 403);
            $record = $access->entries($product)->whereKey($entry)->where('published', false)->lockForUpdate()->firstOrFail();
            $item = Entry::fromModel($record);
            // Statamic propagates saves to localizations. Those and revision workflows need separate authorization.
            abort_if($item->revisionsEnabled() || $item->collection()->autoGeneratesTitles()
                || $item->collection()->structure() || EntryModel::where('origin_id', $entry)->lockForUpdate()->first(), 409);
            $data = $request->validate(['title' => ['required', 'string', 'max:255']]);
            abort_unless($item->set('title', $data['title'])->save(), 409);
        });

        return redirect()->route('team.entry', [$product, $entry]);
    }

    public function update(Request $request, Product $product, int $record, TeamProductAccess $access): RedirectResponse
    {
        DB::transaction(function () use ($request, $product, $record, $access) {
            // Use the current product owner and grant under lock through the write.
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $grant = $access->assignment($request->user(), $product, lock: true);
            [$capability, $field, $max] = match ($request->route()->getName()) {
                'team.campaign.subject' => ['campaigns.edit_subject', 'subject', 255],
                'team.audience.description' => ['audiences.manage_description', 'description', 2000],
                'team.form.headline' => ['forms.manage_headline', 'headline', 255],
            };
            abort_unless($access->allows($grant, $capability), 403);
            $query = match ($field) {
                'subject' => $access->campaigns($product)->where('status', 'draft'),
                'description' => $access->audiences($product),
                'headline' => $access->forms($product),
            };
            $target = $query->whereKey($record)->lockForUpdate()->firstOrFail();
            $target->update($request->validate([$field => ['required', 'string', 'max:'.$max]]));
        }, 3);

        return redirect()->route('team.product', $product);
    }
}
