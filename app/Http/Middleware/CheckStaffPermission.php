<?php

namespace App\Http\Middleware;

use App\Services\PermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permission gate for endpoints that students and instructors also use for
 * their own data (the controller already narrows what they can see). Admins
 * pass; students pass through to that scoping. Instructors pass only on routes
 * declared with the `instructor` flag (`staff.permission:results.view,instructor`).
 * Every other staff account (accountant, operations, custom roles...) must hold
 * the permission through one of its roles.
 */
class CheckStaffPermission
{
    public function __construct(protected PermissionService $permissions)
    {
    }

    public function handle(Request $request, Closure $next, string $permission, ?string $flag = null): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->isAdmin() || $user->isStudent() || ($flag === 'instructor' && $user->isInstructor())) {
            return $next($request);
        }

        // `a.view|b.view` means either permission is enough.
        $alternatives = explode('|', $permission);

        foreach ($alternatives as $code) {
            [$module, $action] = array_pad(explode('.', $code, 2), 2, null);
            if ($this->permissions->can($user, $module, (string) $action)) {
                return $next($request);
            }
        }

        return response()->json(['message' => 'Missing permission: ' . implode(' or ', $alternatives) . '.'], 403);
    }
}

