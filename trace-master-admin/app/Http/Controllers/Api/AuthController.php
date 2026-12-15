<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use App\Helpers\ApiResponse;
use App\Models\UserLoginLog;
use App\Services\UserLoginLogService;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{
    public function __construct(protected UserLoginLogService $userLoginLogService)
    {
    }

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required'
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        // [Kiran-Designx | 2026-06-25] Eager-load menuPermissions.menu so getAllowedMenuKeys() has no extra queries
        // [Kiran-Designx | 2026-08-31] Eager-load submenuTabPermissions for Quality tab filtering on login
        $user = User::where('email',$request->email)->with(['company:id,name', 'menuPermissions.menu', 'submenuTabPermissions'])->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            $this->userLoginLogService->recordLoginFailed(
                $user,
                (string) $request->email,
                UserLoginLog::FAILURE_INVALID_CREDENTIALS,
                $request
            );

            return ApiResponse::error("Invalid credentials",401);
        }
        
        if ($user->status == 0) {
            $this->userLoginLogService->recordLoginFailed(
                $user,
                (string) $request->email,
                UserLoginLog::FAILURE_ACCOUNT_INACTIVE,
                $request
            );

            return ApiResponse::error("Your account is inactive. Please contact your administrator.",401);
        }

        $token = $user->createToken("api-token")->plainTextToken;

        $this->userLoginLogService->recordLoginSuccess($user, $request);

        $userData = $user->toArray();
        $userData['allowed_menus'] = $user->getAllowedMenuKeys();
        $userData['allowed_submenu_tabs'] = $user->getAllowedSubmenuTabs();

        return ApiResponse::success([
            "token" => $token,
            "user" => $userData
        ],"Login successful");
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        $this->userLoginLogService->recordLogout($user, $request);

        $user->currentAccessToken()->delete();

        return ApiResponse::success([],"Logout successful");
    }
}