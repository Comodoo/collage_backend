<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks an account that still has its default password: until the password is
 * changed, the only endpoints available are reading the profile, changing the
 * password and logging out.
 */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->must_change_password) {
            return $next($request);
        }

        $allowed = ($request->isMethod('GET') && $request->is('api/auth/profile'))
            || ($request->isMethod('POST') && $request->is('api/auth/password', 'api/auth/logout'));

        if ($allowed) {
            return $next($request);
        }

        return response()->json([
            'message' => 'You must change your default password before continuing.',
            'code' => 'PASSWORD_CHANGE_REQUIRED',
        ], 403);
    }
}
