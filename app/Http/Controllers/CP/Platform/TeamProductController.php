<?php

namespace App\Http\Controllers\CP\Platform;

use App\Models\EntryModel;
use App\Models\Product;
use App\Services\Newsletter\NewsletterEntryProduct;
use App\Services\Platform\TeamProductAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Statamic\Eloquent\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as Entries;
use Symfony\Component\Yaml\Yaml;

class TeamProductController
{
    public function show(Request $request, Product $product, TeamProductAccess $access)
    {
        $grant = $access->assignment($request->user(), $product);
        $entries = $access->allows($grant, 'entries.view')
            ? $access->entries($product)->orderBy('slug')->simplePaginate(25, ['id', 'slug', 'published'], 'entries') : null;
        $campaigns = $access->campaigns($product)->orderBy('id')->simplePaginate(25, ['id', 'name', 'subject', 'status', 'entry_id'], 'campaigns');
        $audiences = $access->allows($grant, 'audiences.manage_description')
            ? $access->audiences($product)->orderBy('id')->simplePaginate(25, ['id', 'name', 'description'], 'audiences') : null;
        $forms = $access->allows($grant, 'forms.manage_headline')
            ? $access->forms($product)->orderBy('id')->simplePaginate(25, ['id', 'name', 'headline'], 'forms') : null;
        $deliver = $access->allows($grant, 'campaigns.deliver');
        $importIssue = $access->allows($grant, 'entries.import') && $product->default_template_family === 'standard_issue';
        $deliveryGroups = $deliver ? $access->audiences($product)->orderBy('name')->pluck('name', 'id') : collect();
        if ($deliver) {
            $campaigns->getCollection()->load('audiences');
        }
        $uploadBanner = $access->allows($grant, 'assets.upload_override');
        $editSubject = $access->allows($grant, 'campaigns.edit_subject');

        return response()->view('platform.cp.team.product', compact('product', 'entries', 'campaigns', 'audiences', 'forms', 'editSubject', 'uploadBanner', 'deliver', 'deliveryGroups', 'importIssue'))
            ->header('Cache-Control', 'no-store');
    }

    public function entry(Request $request, Product $product, string $entry, TeamProductAccess $access)
    {
        $grant = $access->assignment($request->user(), $product);
        abort_unless($access->allows($grant, 'entries.view'), 403);
        $record = $access->entries($product)->whereKey($entry)->firstOrFail(['slug', 'data', 'published']);

        $publish = $access->allows($grant, 'entries.publish');
        $deliveryGroups = $publish ? $access->audiences($product)->orderBy('name')->pluck('name', 'id') : collect();
        $body = $publish ? $this->paragraphText($record) : null;
        $richPreview = null;
        if ($record->data['imported_from_docx'] ?? false) {
            $content = $record->data['content'] ?? null;
            if (is_string($content)) {
                $handle = app(\App\Services\Newsletter\NewsletterProductSetup::class)->imageContainer($product->organisation);
                $richPreview = preg_replace_callback('~statamic://asset::([a-z0-9_]+)::([a-zA-Z0-9_./-]+)~',
                    fn ($match) => $handle === $match[1] && ! str_contains($match[2], '..')
                        ? e(url(Storage::disk($handle)->url($match[2]))) : '', $content);
            }
        }
        $editBody = $publish && $body !== null;
        $editTitle = ! $record->published && $access->allows($grant, 'entries.edit_title');

        return response()->view('platform.cp.team.entry', compact('product', 'entry', 'record', 'editTitle', 'publish', 'deliveryGroups', 'body', 'editBody', 'richPreview'))->header('Cache-Control', 'no-store');
    }

    public function createIssue(Request $request, Product $product, TeamProductAccess $access): RedirectResponse
    {
        $id = DB::transaction(function () use ($request, $product, $access) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            abort_unless($access->allows($access->assignment($request->user(), $product, lock: true), 'entries.publish'), 403);
            $owner = app(NewsletterEntryProduct::class)->find((string) $product->primary_collection_handle, $product->blueprint_handle);
            abort_unless($owner?->is($product), 409);
            $collection = Collection::findByHandle($product->primary_collection_handle);
            abort_unless($collection && $collection->entryBlueprints()->contains(fn ($blueprint) => $blueprint->handle() === $product->blueprint_handle)
                && ! $collection->structure() && ! $collection->autoGeneratesTitles(), 409);
            $data = $request->validate(['title' => 'required|string|max:255', 'body' => 'required|string|max:50000']);
            $site = $collection->sites()->first();
            abort_unless($site, 409);
            $item = Entries::make()->collection($collection)->blueprint($product->blueprint_handle)
                ->locale($site)->slug(Str::slug($data['title']).'-'.Str::lower(Str::random(12)))
                ->published(false)->data(['title' => $data['title'], 'content' => $this->paragraphs($data['body']), 'author' => $request->user()->id()]);
            if ($item->blueprint()->hasField('subject')) {
                $item->set('subject', $data['title']);
            }
            $this->applyProductLayout($item);
            abort_if($item->revisionsEnabled(), 409);
            if ($collection->dated()) {
                $item->date(now());
            }
            abort_unless($item->save(), 409);
            return $item->id();
        });

        return redirect()->route('team.entry', [$product, $id]);
    }

    public function updateIssue(Request $request, Product $product, string $entry, TeamProductAccess $access): RedirectResponse
    {
        DB::transaction(function () use ($request, $product, $entry, $access) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $grant = $access->assignment($request->user(), $product, lock: true);
            $publish = $request->routeIs('team.entry.publish');
            abort_unless($access->allows($grant, $publish ? 'entries.publish' : 'entries.edit_title'), 403);
            $record = $access->entries($product)->whereKey($entry)->where('published', false)->lockForUpdate()->firstOrFail();
            $item = Entry::fromModel($record);
            // Statamic propagates saves to localizations. Those and revision workflows need separate authorization.
            abort_if($item->revisionsEnabled() || $item->collection()->autoGeneratesTitles()
                || $item->collection()->structure() || EntryModel::where('origin_id', $entry)->lockForUpdate()->first(), 409);
            if ($publish) {
                $request->validate(['confirm' => 'required|accepted']);
                $this->applyProductLayout($item);
                $values = $item->data()->all();
                $values['slug'] = $item->slug();
                if ($item->collection()->dated()) {
                    $values['date'] = $item->date()?->copy();
                }
                $item->blueprint()->fields()->addValues($values)->preProcess()->validate();
                abort_unless($item->publish(['user' => $request->user()]), 409);
                return;
            }
            $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'body' => ['sometimes', 'nullable', 'string', 'max:50000']]);
            if (array_key_exists('body', $data)) {
                abort_unless($access->allows($grant, 'entries.publish') && $this->paragraphText($record) !== null, 403);
                $item->set('content', $this->paragraphs($data['body'] ?? ''));
            }
            abort_unless($item->set('title', $data['title'])->save(), 409);
        });

        return redirect()->route('team.entry', [$product, $entry]);
    }

    // Standalone drafts bypass the native CP form that supplies hidden layout defaults.
    private function applyProductLayout(Entry $item): void
    {
        $collection = $item->collectionHandle();
        $blueprint = $item->blueprint();
        $handle = $blueprint->handle();
        if (! array_key_exists($collection, config('newsletter.collections', []))
            || ! preg_match('/^[a-z0-9_]+$/D', $handle)) {
            return;
        }
        $path = resource_path("blueprints/collections/$collection/$handle.yaml");
        if (! is_file($path)) {
            return;
        }

        $stored = $item->get('template');
        if ($collection === 'foundation_newsletters' && $handle === 'foundation_newsletters') {
            $choice = $item->get('email_template') ?? ($stored === 'emails.foundation.activities'
                ? 'emails/foundation/activities' : 'emails/foundation/weekly');
            abort_unless(in_array($choice, ['emails/foundation/weekly', 'emails/foundation/activities'], true)
                && array_key_exists($choice, $blueprint->field('email_template')?->get('options') ?? []), 409);
            $item->set('email_template', $choice);
            $layout = str_replace('/', '.', $choice);
        } else {
            $fields = collect(Yaml::parseFile($path)['tabs'])->pluck('sections')->flatten(1)->pluck('fields')->flatten(1);
            $layout = $fields->firstWhere('handle', 'template')['field']['default'] ?? null;
            abort_unless(is_string($layout) && $blueprint->field('template')?->get('default') === $layout, 409);
        }
        // Older Behind the Bytes drafts stored the weekly layout. The mail resolver already normalizes these.
        $legacyActivities = $collection === 'foundation_newsletters' && $handle === 'activities' && $stored === 'emails.foundation.weekly';
        abort_unless(view()->exists($layout) && ($legacyActivities || in_array($stored, [null, $layout], true)), 409);
        $item->set('template', $layout);
    }

    // Newsletter blueprints store Bard content as HTML and the mail renderer consumes HTML.
    private function paragraphs(string $body): string
    {
        return implode('', array_map(fn ($line) => '<p>'.e($line).'</p>', preg_split('/\R/u', $body)));
    }

    private function paragraphText(EntryModel $record): ?string
    {
        $html = $record->data['content'] ?? '';
        if ($html === '') {
            return '';
        }
        if (! is_string($html) || ! preg_match_all('~<p>([^<>]*)</p>~u', $html, $matches)) {
            return null;
        }
        $body = implode("\n", array_map(fn ($text) => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1]));

        // Preserve existing markup unless the plain-text editor can reproduce it exactly.
        return $this->paragraphs($body) === $html ? $body : null;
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
