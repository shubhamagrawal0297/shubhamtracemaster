<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-07
// Description : API endpoint to validate admin password for
// gated actions such as reprint on the operator scan page.
// ============================================================

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\AdminActionPasswordService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class AdminActionPasswordController extends Controller
{
    public function __construct(
        protected AdminActionPasswordService $adminActionPasswordService
    ) {
    }

    public function validatePassword(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                // [Kiran-Designx | 2026-08-07] admin_password (not password) — keep reprint auth separate from login
                'admin_password' => 'required|string',
                'type' => 'required|string|in:'.implode(',', AdminActionPasswordService::ALLOWED_TYPES),
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $actor = $request->user();
            if (! $actor) {
                return ApiResponse::error('Unauthenticated.', 401);
            }

            // [Kiran-Designx | 2026-08-07] Reprint gate only; never issues login tokens/sessions
            $result = $this->adminActionPasswordService->validate(
                $actor,
                (string) $request->input('admin_password'),
                (string) $request->input('type')
            );

            return ApiResponse::success($result, 'Admin password validated successfully');
        } catch (InvalidArgumentException $e) {
            $code = (int) ($e->getCode() ?: 400);
            if ($code < 400 || $code > 599) {
                $code = 400;
            }
            // Never return 401 for wrong admin password — that would look like a login/session failure
            if ($code === 401) {
                $code = 403;
            }

            return ApiResponse::error($e->getMessage(), $code);
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
