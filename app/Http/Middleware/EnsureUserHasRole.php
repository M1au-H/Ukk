<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    /**
     * Dipakai di route lewat middleware('role:admin') atau middleware('role:kitchen').
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (in_array($user->role, $roles, true)) {
            return $next($request);
        }

        return response()->json(['message' => 'Forbidden. Akun kamu tidak punya akses ke endpoint ini.'], 403);
    }
}

