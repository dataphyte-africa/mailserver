<?php

namespace Tests\Unit;

use App\Http\Middleware\EnforceCpCollectionOwnership;
use App\Services\Platform\CpOperatorScope;
use App\Services\Platform\NewsletterAssetContainers;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Mockery;
use Tests\CreatesApplication;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EnforceCpCollectionOwnershipTest extends TestCase
{
    use CreatesApplication;

    public function test_organisation_admin_campaign_write_reaches_scoped_campaign_routes(): void
    {
        config(['platform.organisation_team_enabled' => true]);
        $scope = Mockery::mock(CpOperatorScope::class);
        $scope->shouldReceive('isSuper')->once()->andReturn(false);
        $scope->shouldReceive('managerOrganisationId')->andReturn(2);
        $request = Request::create('/cp/newsletter/campaigns', 'POST', ['action' => 'draft']);
        $route = new Route('POST', 'cp/newsletter/campaigns', fn () => null);
        $route->name('statamic.cp.newsletter.campaigns.store');
        $request->setRouteResolver(fn () => $route);

        $response = (new EnforceCpCollectionOwnership($scope, app(NewsletterAssetContainers::class)))
            ->handle($request, fn () => new Response('passed', 200));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_organisation_admin_cannot_send_through_the_campaign_store_route(): void
    {
        config(['platform.organisation_team_enabled' => true]);
        $scope = Mockery::mock(CpOperatorScope::class);
        $scope->shouldReceive('isSuper')->once()->andReturn(false);
        $scope->shouldReceive('managerOrganisationId')->once()->andReturn(2);
        $request = Request::create('/cp/newsletter/campaigns', 'POST', ['action' => 'send']);
        $route = new Route('POST', 'cp/newsletter/campaigns', fn () => null);
        $route->name('statamic.cp.newsletter.campaigns.store');
        $request->setRouteResolver(fn () => $route);

        $this->expectException(HttpException::class);
        (new EnforceCpCollectionOwnership($scope, app(NewsletterAssetContainers::class)))
            ->handle($request, fn () => new Response('passed', 200));
    }
}
