<?php

namespace App\Services\Platform;

use App\Models\Campaign;
use App\Models\EntryModel;
use App\Models\Product;
use App\Models\ProductForm;
use App\Models\SubscriberGroup;
use Illuminate\Database\Eloquent\Builder;
use Statamic\Contracts\Auth\User;

class TeamProductAccess
{
    private const CAPABILITIES = [
        'entries.publish' => [OrganisationTeam::EDITOR],
        'entries.import' => [OrganisationTeam::EDITOR, 'organisation_admin'],
        'campaigns.deliver' => [OrganisationTeam::EDITOR],
        'entries.edit_title' => [OrganisationTeam::EDITOR, 'editor', 'manager'],
        'entries.view' => [OrganisationTeam::EDITOR, 'organisation_admin', 'editor', 'manager', 'reviewer', 'approver'],
        'assets.upload_override' => [OrganisationTeam::EDITOR, 'editor', 'manager'],
        'campaigns.edit_subject' => [OrganisationTeam::EDITOR, 'editor', 'manager'],
        'audiences.manage_memberships' => ['organisation_admin', 'manager'],
        'audiences.manage_description' => ['organisation_admin', 'manager'],
        'forms.manage_headline' => ['organisation_admin', 'manager'],
    ];

    public function __construct(private OrganisationTeam $team) {}

    public function assignment(User $user, Product $product, bool $lock = false): object
    {
        $managers = $this->team->managedProducts($user)->where('products.id', $product->id);
        $manager = ($lock ? $managers->lockForUpdate() : $managers)->first();
        if ($manager) {
            return $manager;
        }
        $query = $this->team->assignedProducts($user)->where('products.id', $product->id)
            ->where('products.organisation_id', $product->organisation_id);
        $grant = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($grant, 403);

        return $grant;
    }

    public function allows(object $grant, string $capability): bool
    {
        return in_array($grant->role, self::CAPABILITIES[$capability] ?? [], true);
    }

    public function entries(Product $product): Builder
    {
        // Ambiguous collection/blueprint pairs have no single product owner.
        $query = EntryModel::query()->where('collection', $product->primary_collection_handle)
            ->where('blueprint', $product->blueprint_handle)->whereNull('origin_id');
        return $query->where('collection', '!=', '')->where('blueprint', '!=', '')
            ->whereNotExists(fn ($others) => $others->select('id')->from('products')
                ->whereColumn('products.primary_collection_handle', 'entries.collection')
                ->whereColumn('products.blueprint_handle', 'entries.blueprint')
                ->where('products.id', '!=', $product->id));
    }

    public function campaigns(Product $product): Builder
    {
        return Campaign::where('organisation_id', $product->organisation_id)->where('product_id', $product->id)
            ->where('collection', '!=', '')->where('collection', $product->primary_collection_handle)
            ->where('audience_scope', 'product_public')
            ->where(fn ($query) => $query->whereNull('entry_id')
                ->orWhereIn('entry_id', $this->entries($product)->select('id')));
    }

    public function audiences(Product $product): Builder
    {
        return SubscriberGroup::where('organisation_id', $product->organisation_id)->where('product_id', $product->id)
            ->where('audience_scope', 'product_public')->where('collection_handle', '!=', '')
            ->where('collection_handle', $product->primary_collection_handle)->whereNull('archived_at');
    }

    public function forms(Product $product): Builder
    {
        return ProductForm::where('organisation_id', $product->organisation_id)->where('product_id', $product->id)
            ->where('form_scope', 'product')->where('status', 'draft');
    }
}
