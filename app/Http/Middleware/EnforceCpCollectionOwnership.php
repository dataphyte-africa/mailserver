<?php

namespace App\Http\Middleware;

use App\Services\Platform\CpOperatorScope;
use App\Services\Platform\NewsletterAssetContainers;
use App\Services\Newsletter\NewsletterEntryProduct;
use App\Services\Platform\TeamProductAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnforceCpCollectionOwnership
{
    public function __construct(
        private readonly CpOperatorScope $scope,
        private readonly NewsletterAssetContainers $assetContainers,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->scope->isSuper($request->user())) {
            return $next($request);
        }

        if (config('platform.organisation_team_enabled') && ! $request->isMethodSafe()
            && $this->scope->managerOrganisationId($request->user()) !== null) {
            if ($request->routeIs('statamic.cp.collections.entries.*')) {
                abort(403);
            }
            if ($request->routeIs('statamic.cp.newsletter.campaigns.*')) {
                abort_unless($request->routeIs('statamic.cp.newsletter.campaigns.store')
                    && $request->input('action') === 'draft', 403);
            }
        }

        // Product invitations authorize only the separate assigned-products workspace.
        // Keep existing delegated organisations available to shared identities.
        $actor = $request->user();
        if (config('platform.organisation_team_enabled') && $actor && DB::table('team_product_grants')
            ->join('users', 'users.id', '=', 'team_product_grants.user_id')
            ->where('users.statamic_user_id', $actor->getAuthIdentifier())->exists()
            && $this->scope->availableOrganisations($actor)->isEmpty()) {
            if ($request->routeIs('statamic.cp.collections.entries.edit')) {
                $entry = $request->route('entry');
                $collection = $request->route('collection');
                abort_unless($entry instanceof \Statamic\Contracts\Entries\Entry
                    && $collection instanceof \Statamic\Contracts\Entries\Collection
                    && $entry->collectionHandle() === $collection->handle(), 403);
                $product = app(NewsletterEntryProduct::class)->find($collection->handle(), $entry->blueprint()?->handle());
                abort_unless($product, 403);
                $access = app(TeamProductAccess::class);
                abort_unless($access->allows($access->assignment($actor, $product), 'entries.view')
                    && $access->entries($product)->whereKey($entry->id())->exists(), 403);

                return redirect()->route('team.entry', [$product, $entry->id()]);
            }
            if ($request->routeIs('statamic.cp.index', 'statamic.cp.dashboard')) {
                return redirect()->route('team.workspace');
            }
            abort(403);
        }

        if ($request->is('cp/assets-fieldtype')) {
            $ids = $request->input('assets', []);
            abort_unless($request->isMethod('POST') && is_array($ids)
                && collect($ids)->every(function ($id) use ($request) {
                    if (! is_string($id) || ! str_contains($id, '::')) {
                        return false;
                    }
                    return $this->assetContainers->canUse($request->user(), explode('::', $id, 2)[0]);
                }), 403);
            return $next($request);
        }

        if ($request->is('cp/assets') && $request->isMethod('POST')) {
            abort_unless($this->assetContainers->canUse($request->user(), (string) $request->input('container')), 403);
            return $next($request);
        }

        if ($request->isMethod('GET') && preg_match('~^cp/assets/browse/(?:folders|search)/([^/]+)(?:/.*)?$~', $request->path(), $matches)) {
            abort_unless($this->assetContainers->canUse($request->user(), $matches[1]), 403);
            return $next($request);
        }

        abort_if($request->routeIs('statamic.cp.user.exists'), 403);
        $cpPrefix = trim(config('statamic.cp.route', 'cp'), '/');
        foreach (['forms', 'assets', 'assets-fieldtype', 'blueprints', 'globals', 'navigation', 'taxonomies', 'users', 'roles', 'user-groups', 'permissions', 'search'] as $path) {
            abort_if($request->is("{$cpPrefix}/{$path}") || $request->is("{$cpPrefix}/{$path}/*"), 403);
        }

        if (! $request->is('cp/collections/*')) {
            return $next($request);
        }

        abort_if($request->is('cp/collections/actions*') || $request->is('cp/collections/*/actions*'), 403);

        $collection = $request->route('collection');
        if ($collection !== null) {
            $handle = is_string($collection) ? $collection : $collection->handle();
            abort_unless($this->scope->canCollection($request->user(), $handle), 403);
        }

        return $next($request);
    }
}
