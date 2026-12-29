<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class OrganisationTeamEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('platform.organisation_team_enabled'), 404);

        $response = $next($request);
        if (in_array($response->getStatusCode(), [403, 404], true)) {
            Log::notice('Organisation team request denied', [
                'actor' => $request->user()?->getAuthIdentifier(),
                'organisation' => $request->route('organisation'),
                'route' => $request->route()?->getName(),
                'status' => $response->getStatusCode(),
            ]);
        }

        return $response;
    }
}
