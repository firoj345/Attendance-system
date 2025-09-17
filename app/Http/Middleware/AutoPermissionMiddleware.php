<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class AutoPermissionMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $action = $request->route()->getActionName(); // Full: App\Http\Controllers\UserController@index
        $user = Auth::user();

        // Extract only Controller@method part
        $controllerAction = Str::after($action, 'App\\Http\\Controllers\\');

        // Load permission map
        $map = config('permission_map');

        if (isset($map[$controllerAction])) {
            $permission = $map[$controllerAction];

            if (!$user || !$request->user->hasPermission($permission)) {
                return response()->json(['message' => 'Forbidden: missing permission ' . $permission], 403);
            }
        }

        return $next($request);
    }
}
