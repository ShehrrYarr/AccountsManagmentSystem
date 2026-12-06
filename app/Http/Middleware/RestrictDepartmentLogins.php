<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A department login may only see its own area: its dashboard, its ledger (and the downloads),
 * its profile and signing out. Every other page and API endpoint answers 403, so the rest of AMS
 * never has to think about department logins.
 */
class RestrictDepartmentLogins
{
    /** Website routes a department login may open. */
    public const WEB = ['home', 'logout', 'profile', 'department.*'];

    /** API paths (under api/v1/) a department login may call. */
    public const API = ['auth/me', 'auth/logout', 'auth/devices', 'auth/devices/*', 'department', 'department/*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isDepartment()) {
            $allowed = $request->is('api/*')
                ? $request->is(...array_map(fn ($p) => 'api/v1/'.$p, self::API))
                : $request->routeIs(...self::WEB);

            abort_unless($allowed, 403, 'This page is not part of your department login.');
        }

        return $next($request);
    }
}
