<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Helpers\ApiResponse;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next)
    {

        $user = $request->user();

        //allow super admin to access all routes
        if ($user->role_id == 1) {
            return $next($request);
        }

        //allow admin to access only admin routes
        if (!$user || $user->role_id !== 2) {
            return ApiResponse::error("Only admin can perform this action",403);
        }

        return $next($request);
    }
}