<?php

namespace App\Http\Middleware;

use App\Helpers\RolePermission;
use Closure;
use Illuminate\Http\Request;

class CanDeleteMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        if (! RolePermission::canDelete($request->user())) {
            return RolePermission::deleteForbiddenResponse();
        }

        return $next($request);
    }
}
