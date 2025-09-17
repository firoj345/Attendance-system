<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class TenantMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('api')->user();

        if ($user && $user->role_id === 1 && $user->tenant_id === null) {
            return $next($request);
        }
        if (auth('api')->check() && !auth('api')->user()->tenant_id) {
            return response()->json(['error' => 'No tenant assigned.'], 403);
        }
        return $next($request);
    }
}
