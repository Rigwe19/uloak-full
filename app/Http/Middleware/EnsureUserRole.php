<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserRole
{
    /**
     * Restrict a route to one or more account roles (`role:creator`).
     *
     * Guests pass through; the `auth` middleware decides their fate. On the
     * web a wrong-role user is sent to their own home instead of a dead 403.
     * JSON clients get a structured 403 so the app can route them.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $allowed = array_filter(array_map(fn (string $role) => UserRole::tryFrom($role), $roles));

        if ($user->is_admin || in_array($user->role, $allowed, true)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'This area is not available for your account type.',
                'role' => $user->role?->value,
            ], 403);
        }

        return redirect($user->homePath());
    }
}
