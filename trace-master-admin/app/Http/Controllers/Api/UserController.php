<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Helpers\ApiResponse;
use App\Models\UserLineMapping;
use App\Rules\PasswordPolicy;
use App\Rules\ActiveUserEmail;
use App\Services\UserLoginLogService;

class UserController extends Controller
{
    public function __construct(protected UserLoginLogService $userLoginLogService)
    {
    }

    public function store(Request $request)
    {
        $authUser = $request->user();

        $validator = Validator::make($request->all(),[
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', ActiveUserEmail::rule()],
            'role_id' => 'required|in:2,3',
            'password' => PasswordPolicy::rules(true),
            'line_id' => 'nullable|integer|exists:lines,id',
            'stage_id' => 'nullable|integer|exists:stages,id',
            'line_ids' => 'nullable|array',
            'line_ids.*' => 'exists:lines,id'
        ], PasswordPolicy::messages());

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        // [Kiran-Designx | 2026-09-01] Only Super Admin may create Admin accounts
        if ((int) $request->role_id === 2 && (int) $authUser->role_id !== 1) {
            return ApiResponse::error("Only Super Admin can create Admin accounts", 403);
        }

        // Role permission check
        if ($authUser->role_id == 2 && $request->role_id == 2) {
            return ApiResponse::error("Admin cannot create another admin",403);
        }

        if ($authUser->role_id == 3) {
            return ApiResponse::error("User not authorized",403);
        }

        DB::beginTransaction();

        try {

            // Create user
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'role_id' => $request->role_id,
                'line_id' => $request->line_id,
                'stage_id' => $request->stage_id,
                'password' => Hash::make($request->password),
                'status' => 1,
                'company_id' => $authUser->company_id ? $authUser->company_id : 1
            ]);

            // Insert line mappings
            $lineMappings = [];
            if($request->line_ids){
                foreach ($request->line_ids as $lineId) {
                    $lineMappings[] = [
                        'user_id' => $user->id,
                        'line_id' => $lineId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                UserLineMapping::insert($lineMappings);
            }

            DB::commit();

            return ApiResponse::success($user,"User created successfully");

        } catch (\Exception $e) {
            DB::rollBack();
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function update(Request $request, $id)
    {
        $authUser = $request->user();

        $validator = Validator::make($request->all(),[
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', ActiveUserEmail::rule((int) $id)],
            'role_id' => 'required|in:2,3',
            'password' => PasswordPolicy::rules(false),
            'line_id' => 'nullable|integer|exists:lines,id',
            'stage_id' => 'nullable|integer|exists:stages,id',
            'line_ids' => 'nullable|array',
            'line_ids.*' => 'exists:lines,id',
        ], PasswordPolicy::messages());

        if ($validator->fails()) {
            return ApiResponse::error(
                $validator->errors()->first(),
                422,
                $validator->errors()
            );
        }

        // [Kiran-Designx | 2026-09-01] Only Super Admin may assign or update Admin accounts
        if ((int) $request->role_id === 2 && (int) $authUser->role_id !== 1) {
            return ApiResponse::error("Only Super Admin can assign Admin role", 403);
        }

        // Role permission check
        if ($authUser->role_id == 2 && $request->role_id == 2) {
            return ApiResponse::error("Admin cannot update another admin",403);
        }

        if ($authUser->role_id == 3) {
            return ApiResponse::error("User not authorized",403);
        }

        // Find user
        $user = User::find($id);
        if (!$user) {
            return ApiResponse::error("User not found",404);
        }

        DB::beginTransaction(); // ✅ START

        try {

            // ✅ Update user
            $user->update([
                'name' => $request->name,
                'email' => $request->email,
                'role_id' => $request->role_id,
                'line_id' => $request->line_id,
                'stage_id' => $request->stage_id,
                'password' => $request->password 
                    ? Hash::make($request->password) 
                    : $user->password,
                'status' => 1,
                'company_id' => $user->company_id ? $user->company_id : 1
            ]);

            // ✅ Handle line mappings ONLY if provided
            if ($request->has('line_ids')) {

                $newLineIds = $request->line_ids ?? [];

                $existingLineIds = UserLineMapping::where('user_id', $user->id)
                    ->whereNull('deleted_at')
                    ->pluck('line_id')
                    ->toArray();

                // 🔴 Soft delete removed lines
                $toDelete = array_diff($existingLineIds, $newLineIds);

                if (!empty($toDelete)) {
                    UserLineMapping::where('user_id', $user->id)
                        ->whereIn('line_id', $toDelete)
                        ->update(['deleted_at' => now()]);
                }

                // 🟢 Insert / Restore
                $toInsert = array_diff($newLineIds, $existingLineIds);

                foreach ($toInsert as $lineId) {

                    $mapping = UserLineMapping::where('user_id', $user->id)
                        ->where('line_id', $lineId)
                        ->first();

                    if ($mapping) {
                        $mapping->update(['deleted_at' => null]); // restore
                    } else {
                        UserLineMapping::create([
                            'user_id' => $user->id,
                            'line_id' => $lineId
                        ]);
                    }
                }
            }

            DB::commit(); // ✅ COMMIT

            return ApiResponse::success($user, "User updated successfully");

        } catch (\Exception $e) {

            DB::rollBack(); // ✅ ROLLBACK

            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function index(Request $request)
    {
        try {

            $user = $request->user();

            // [Kiran-Designx | 2026-09-01] Super Admin sees Admins + Operators; Admin sees Operators only
            $roles = (int) $user->role_id === 1 ? [2, 3] : [3];
            $search = $request->search;
            $limit = $request->limit ?? 10;
            $offset = $request->offset ?? 0;

            $query = User::with(['role', 'line:id,name', 'stage:id,name'])
                ->where('company_id',$user->company_id)
                ->select(
                    'id',
                    'name',
                    'email',
                    'role_id',
                    'line_id',
                    'stage_id',
                    'status',
                    'created_at'
                )
                ->whereIn('role_id',$roles)
                ->when($search, function ($q) use ($search) {
                    $q->where(function ($sub) use ($search) {
                        $sub->where('name','like',"%{$search}%")
                            ->orWhere('email','like',"%{$search}%")
                            ->orWhere('id','like',"{$search}")
                            ->orWhere('created_at','like',"%{$search}%");
                    })
                    ->orWhereHas('role', function ($r) use ($search) {
                        if(strtolower($search) == 'operator'){
                            $r->where('name','user');
                        }else{
                            $r->where('display_name','like',"%{$search}%");
                        }
                    });
                });

            $total = $query->count();

            $users = $query->orderBy('id','desc')
                ->offset($offset)
                ->limit($limit)
                ->get();

            $users = $users->map(function ($item) {
                $item->line_name = $item->line?->name;
                $item->stage_name = $item->stage?->name;
                return $item;
            });

            return ApiResponse::success([
                'total' => $total,
                'offset' => (int)$offset,
                'limit' => (int)$limit,
                'records' => $users
            ],"Users fetched successfully");

        } catch (\Exception $e) {

            return ApiResponse::error($e->getMessage(),500);

        }
    }

    public function details(Request $request,$id)
    {
        $user = $request->user();
        $user = User::find($id);
        if(!$user){
            return ApiResponse::error("User not found",404);
        }
        return ApiResponse::success($user,"User details fetched successfully");
    }

    public function delete(Request $request,$id)
    {
        $user = $request->user();
        $user = User::find($id);
        if(!$user){
            return ApiResponse::error("User not found",404);
        }
        $user->delete();
        return ApiResponse::success($user,"User deleted successfully");
    }

    public function updateProfile(Request $request)
    {
        try {
            $user = $request->user();

            $validator = Validator::make($request->all(), [
                'name' => 'sometimes|required|string|max:255',
                'profile_pic' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            if (!$request->has('name') && !$request->hasFile('profile_pic')) {
                return ApiResponse::error('No profile changes provided', 422);
            }

            $updates = [];

            if ($request->filled('name')) {
                $updates['name'] = $request->name;
            }

            if ($request->hasFile('profile_pic')) {
                $file = $request->file('profile_pic');
                $filename = uniqid() . '.' . $file->getClientOriginalExtension();
                $profilePicPath = $file->storeAs('profile_pics', $filename, 'public');

                if ($user->profile_pic && Storage::disk('public')->exists($user->profile_pic)) {
                    Storage::disk('public')->delete($user->profile_pic);
                }

                $updates['profile_pic'] = $profilePicPath;
            }

            $user->update($updates);
            $user->refresh();

            return ApiResponse::success($user, 'Profile updated successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function changePassword(Request $request)
    {
        try {
            $user = $request->user();

            $validator = Validator::make($request->all(), [
                'old_password'     => 'required',
                'password'         => PasswordPolicy::rules(true),
                'confirm_password' => 'required|same:password',
            ], PasswordPolicy::messages());

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            if (! Hash::check($request->old_password, $user->password)) {
                return ApiResponse::error('Current password is incorrect.', 422);
            }

            if (Hash::check($request->password, $user->password)) {
                return ApiResponse::error('New password must be different from the current password.', 422);
            }

            $user->update(['password' => Hash::make($request->password)]);

            // [Kiran-Designx | 2026-09-16] Audit log for successful password change (before token revoke)
            $this->userLoginLogService->recordPasswordChanged($user, $request);

            // Revoke all tokens — logs the user out from every device.
            $user->tokens()->delete();

            return ApiResponse::success([], 'Password changed successfully. You have been logged out from all devices.');
        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function changeStatus(Request $request,$id)
    {
        try{
            $user = $request->user();
            $user = User::find($id);
            if(!$user){
                return ApiResponse::error("User not found",404);
            }
            $validator = Validator::make($request->all(),[
                'status' => 'required|in:1,0'
            ]);
            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }
            $user->update([
                'status' => $request->status
            ]);
            return ApiResponse::success($user,"User status changed successfully");
        }
        catch(Exception $e){
            return ApiResponse::error($e->getMessage(),500);
        }
    }
}