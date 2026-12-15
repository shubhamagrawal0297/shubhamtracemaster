<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\IssueType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
class IssueTypeController extends Controller
{
    public function options(Request $request)
    {
        try {
            $records = IssueType::query()
                ->select(['id', 'name'])
                ->where('status', 1)
                ->orderBy('name')
                ->get()
                ->map(function (IssueType $row) {
                    return [
                        'id' => (int) $row->id,
                        'name' => (string) $row->name,
                    ];
                })
                ->values()
                ->all();

            return ApiResponse::success($records, 'Issue type options fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function index(Request $request)
    {
        try {
            $search = $request->query('search');
            $statusFilter = $request->query('status');

            $query = IssueType::query()
                ->select([
                    'id',
                    'name',
                    'status',
                    'created_at',
                ])
                ->orderBy('id', 'desc');

            if (is_string($search) && trim($search) !== '') {
                $term = trim($search);
                $query->where(function ($q) use ($term) {
                    $q->where('name', 'like', '%'.$term.'%')
                        ->orWhere('id', 'like', "{$term}");
                });
            }

            if ($statusFilter !== null && $statusFilter !== '') {
                $query->where('status', (int) $statusFilter);
            }

            $records = $query->get()->map(function (IssueType $row) {
                return [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'status' => (int) $row->status,
                    'status_name' => $row->status_name,
                    'created_at' => optional($row->created_at)->toISOString(),
                ];
            });

            return ApiResponse::success([
                'total' => $records->count(),
                'records' => $records->values()->all(),
            ], 'Issue types fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function show(Request $request, int $id)
    {
        try {
            $issueType = IssueType::query()->find($id);

            if (! $issueType) {
                return ApiResponse::error('Issue type not found', 404);
            }

            return ApiResponse::success([
                'id' => (int) $issueType->id,
                'name' => (string) $issueType->name,
                'status' => (int) $issueType->status,
                'status_name' => $issueType->status_name,
                'created_at' => optional($issueType->created_at)->toISOString(),
                'updated_at' => optional($issueType->updated_at)->toISOString(),
            ], 'Issue type fetched successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'name' => 'required|string|max:255|unique:issue_types,name',
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $userId = auth()->id();

            $issueType = IssueType::create([
                'name' => trim((string) $request->name),
                'status' => 1,
                'created_by' => $userId ? (int) $userId : null,
                'updated_by' => $userId ? (int) $userId : null,
            ]);

            return ApiResponse::success([
                'id' => (int) $issueType->id,
                'name' => (string) $issueType->name,
                'status' => (int) $issueType->status,
                'status_name' => $issueType->status_name,
                'created_at' => optional($issueType->created_at)->toISOString(),
            ], 'Issue type created successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function update(Request $request, int $id)
    {
        try {
            $issueType = IssueType::query()->find($id);

            if (! $issueType) {
                return ApiResponse::error('Issue type not found', 404);
            }

            $validator = Validator::make($request->all(), [
                'name' => 'required|string|max:255|unique:issue_types,name,'.$issueType->id,
            ]);

            if ($validator->fails()) {
                return ApiResponse::error(
                    $validator->errors()->first(),
                    422,
                    $validator->errors()
                );
            }

            $userId = auth()->id();

            $issueType->update([
                'name' => trim((string) $request->name),
                'updated_by' => $userId ? (int) $userId : null,
            ]);

            $issueType->refresh();

            return ApiResponse::success([
                'id' => (int) $issueType->id,
                'name' => (string) $issueType->name,
                'status' => (int) $issueType->status,
                'status_name' => $issueType->status_name,
                'created_at' => optional($issueType->created_at)->toISOString(),
                'updated_at' => optional($issueType->updated_at)->toISOString(),
            ], 'Issue type updated successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function destroy(Request $request, int $id)
    {
        try {
            $issueType = IssueType::query()->find($id);

            if (! $issueType) {
                return ApiResponse::error('Issue type not found', 404);
            }

            $issueType->delete();

            return ApiResponse::success([], 'Issue type deleted successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function toggleStatus(Request $request, int $id)
    {
        try {
            $issueType = IssueType::query()->find($id);

            if (! $issueType) {
                return ApiResponse::error('Issue type not found', 404);
            }

            $userId = auth()->id();
            $next = (int) $issueType->status === 1 ? 0 : 1;

            $issueType->update([
                'status' => $next,
                'updated_by' => $userId ? (int) $userId : null,
            ]);

            $issueType->refresh();

            return ApiResponse::success([
                'id' => (int) $issueType->id,
                'name' => (string) $issueType->name,
                'status' => (int) $issueType->status,
                'status_name' => $issueType->status_name,
                'updated_at' => optional($issueType->updated_at)->toISOString(),
            ], 'Issue type status updated successfully');
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
