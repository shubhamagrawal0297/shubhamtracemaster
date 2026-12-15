<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-09-16
// Description : Fail-safe login/logout audit logging for auth events.
// ============================================================

namespace App\Services;

use App\Models\User;
use App\Models\UserLoginLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class UserLoginLogService
{
    // [Kiran-Designx | 2026-09-16] Record successful login after credentials are validated
    public function recordLoginSuccess(User $user, Request $request): void
    {
        $this->safeWrite(
            UserLoginLog::EVENT_LOGIN_SUCCESS,
            strtolower(trim((string) $request->email)),
            $user,
            null,
            $request
        );
    }

    // [Kiran-Designx | 2026-09-16] Record failed login — user may be null when email is unknown
    public function recordLoginFailed(
        ?User $user,
        string $email,
        string $failureReason,
        Request $request
    ): void {
        $this->safeWrite(
            UserLoginLog::EVENT_LOGIN_FAILED,
            strtolower(trim($email)),
            $user,
            $failureReason,
            $request
        );
    }

    // [Kiran-Designx | 2026-09-16] Record logout before the Sanctum token is revoked
    public function recordLogout(User $user, Request $request): void
    {
        $this->safeWrite(
            UserLoginLog::EVENT_LOGOUT,
            strtolower(trim((string) $user->email)),
            $user,
            null,
            $request
        );
    }

    // [Kiran-Designx | 2026-09-16] Record successful password change before tokens are revoked
    public function recordPasswordChanged(User $user, Request $request): void
    {
        $this->safeWrite(
            UserLoginLog::EVENT_PASSWORD_CHANGED,
            strtolower(trim((string) $user->email)),
            $user,
            null,
            $request
        );
    }

    private function safeWrite(
        string $eventType,
        string $emailAttempted,
        ?User $user,
        ?string $failureReason,
        Request $request
    ): void {
        try {
            UserLoginLog::withoutGlobalScopes()->create([
                'company_id' => $user?->company_id,
                'user_id' => $user?->id,
                'email_attempted' => $emailAttempted,
                'event_type' => $eventType,
                'ip_address' => $request->ip(),
                'user_agent' => $this->resolveUserAgent($request),
                'failure_reason' => $failureReason,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('User login audit log write failed', [
                'event_type' => $eventType,
                'email_attempted' => $emailAttempted,
                'user_id' => $user?->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function resolveUserAgent(Request $request): ?string
    {
        $userAgent = trim((string) $request->userAgent());

        return $userAgent !== '' ? $userAgent : null;
    }
}
