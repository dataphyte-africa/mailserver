<?php

namespace App\Services\Newsletter;

use App\Models\Organisation;
use App\Models\Product;
use App\Models\ProductForm;
use App\Services\Forms\ProductFormSubscriptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Symfony\Component\Yaml\Yaml;

class NewsletterProductSetup
{
    public function create(Organisation $organisation, string $name, string $description): Product
    {
        return DB::transaction(function () use ($organisation, $name, $description) {
            $organisation = Organisation::lockForUpdate()->where('status', 'active')->findOrFail($organisation->id);
            $name = trim($name);
            $suffix = Str::slug($name);
            if ($suffix === '' || strlen($suffix) > 160) {
                throw ValidationException::withMessages(['name' => 'Use a shorter publication name containing letters or numbers.']);
            }
            $slug = "publication-{$organisation->id}-{$suffix}";
            $collection = $organisation->primary_collection_handle ?: "organisation_{$organisation->id}_newsletters";
            $handle = str_replace('-', '_', $slug);
            $namespace = "collections.{$collection}";
            $existing = Product::where('slug', $slug)->first();
            if ($existing && $existing->organisation_id == $organisation->id && $existing->name === $name
                && $existing->default_template_family === 'standard_issue' && $existing->blueprint_handle === $handle
                && $existing->primary_collection_handle === $collection) {
                return $existing;
            }
            if ($existing || Blueprint::find("{$namespace}.{$handle}")) {
                throw ValidationException::withMessages(['name' => 'A publication with a similar name already exists.']);
            }

            if (! Collection::findByHandle($collection)) {
                Collection::make($collection)->title($organisation->name.' newsletters')->dated(true)->sortDirection('desc')->save();
            }
            if (! $organisation->primary_collection_handle) {
                $organisation->update(['primary_collection_handle' => $collection]);
            }

            $this->preserveLegacyFormChoices($organisation);
            $product = $organisation->products()->create([
                'name' => $name, 'slug' => $slug, 'status' => 'active', 'product_type' => 'newsletter',
                'primary_collection_handle' => $collection, 'blueprint_handle' => $handle,
                'default_template_family' => 'standard_issue',
            ]);
            $blueprint = Yaml::parseFile(resource_path('newsletter/standard-issue.yaml'));
            Blueprint::make($handle)->setNamespace($namespace)->setContents(['title' => $name] + $blueprint)->save();
            $group = $product->subscriberGroups()->create([
                'organisation_id' => $organisation->id, 'collection_handle' => $collection,
                'name' => $name, 'slug' => $slug, 'description' => $description,
                'audience_scope' => 'product_public', 'is_public_preference' => true,
            ]);
            $group->subGroups()->create(['name' => $name, 'slug' => 'subscribers', 'purpose' => 'preference']);

            return $product;
        });
    }

    private function preserveLegacyFormChoices(Organisation $organisation): void
    {
        $forms = ProductForm::where('organisation_id', $organisation->id)->where('form_scope', 'organisation')
            ->where('mode', 'subscription')->lockForUpdate()->get();
        $ids = null;
        foreach ($forms as $form) {
            $settings = $form->settings ?? [];
            if (! array_key_exists('public_preference_group_ids', $settings)) {
                $ids ??= app(ProductFormSubscriptionService::class)->availablePreferencesForOrganisations([$organisation->id])->modelKeys();
                $form->update(['settings' => $settings + ['public_preference_group_ids' => $ids]]);
            }
        }
    }
}
