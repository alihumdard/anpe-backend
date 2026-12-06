<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a request whose role does not hold the permission named on the
 * route.
 *
 * The matrix lives in the database so an administrator can change it
 * without a developer, which is only true if the server reads it: it was
 * shown on the administration screen and enforced nowhere, so a role
 * could reach an endpoint its own permissions denied it.
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $role = $request->user()?->role;

        abort_if($role === null, 401);

        // Cached: the matrix is 56 rows that change rarely, and every
        // authenticated request would otherwise query it.
        $allowed = Cache::remember(
            "permission:{$role}:{$permission}",
            now()->addMinutes(10),
            fn () => (bool) DB::table('role_permissions')
                ->where('role', $role)
                ->where('permission', $permission)
                ->value('autorise'),
        );

        abort_if(! $allowed, 403, 'Action non autorisee pour ce profil.');

        return $next($request);
    }
}
