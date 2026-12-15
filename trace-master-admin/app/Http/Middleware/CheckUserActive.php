<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-06-25
// Description : Security middleware — runs on every API request.
// If the authenticated user has been disabled (status=0) or soft-
// deleted, the current Sanctum token is revoked immediately so the
// session becomes invalid and the frontend auto-logouts on the next
// request (401 interceptor in apiInstances.js handles the redirect).
// ============================================================

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Helpers\ApiResponse;

class CheckUserActive
{
    public function handle(Request $request, Closure $next)
    {
        // Resolve the user via Sanctum (result is cached — no extra DB hit for routes
        // that already have auth:sanctum applied after this middleware runs)
        $user = auth('sanctum')->user();

        if ($user) {
            // [Kiran-Designx | 2026-06-25] Block and revoke token if user is disabled or soft-deleted
            if ($user->trashed() || $user->status == 0) {
                $user->currentAccessToken()?->delete();
                return ApiResponse::error(
                    "Your account has been deactivated. Please contact your administrator.",
                    401
                );
            }
        }

        return $next($request);
    }
}
