<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-11
// Description : Fail-safe activity audit logging for admin save actions.
// ============================================================

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ActivityLogService
{
    public const SUBJECT_PRODUCTION_MODEL = 'production_model';

    public const SUBJECT_MODEL_STAGE_CONFIG = 'model_stage_config';

    public const SUBJECT_STAGE = 'stage';

    public const SUBJECT_PRINTING_MASTER = 'printing_master';

    public const SUBJECT_PART = 'part';

    public const SUBJECT_PRODUCTION_PLANNING = 'production_planning';

    public const SUBJECT_PRODUCTION_PLANNING_STAGE = 'production_planning_stage';

    public const ACTION_CREATED = 'created';

    public const ACTION_UPDATED = 'updated';

    public const ACTION_DELETED = 'deleted';

    // [Kiran-Designx | 2026-08-11] Description-only audit logs — no old/new diffs to keep DB light
    public function record(
        string $action,
        string $subjectType,
        int $subjectId,
        ?string $subjectLabel,
        string $actionDescription,
        ?Request $request = null,
        ?array $extraMetadata = null
    ): void {
        $this->safeWrite(
            $action,
            $subjectType,
            $subjectId,
            $subjectLabel,
            $request,
            array_merge(
                ['action_description' => $actionDescription],
                $extraMetadata ?? []
            )
        );
    }

    private function safeWrite(
        string $action,
        string $subjectType,
        int $subjectId,
        ?string $subjectLabel,
        ?Request $request = null,
        ?array $metadata = null
    ): void {
        try {
            $user = $request?->user() ?? auth()->user();

            ActivityLog::withoutGlobalScopes()->create([
                'company_id' => $user?->company_id,
                'user_id' => $user?->id,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'subject_label' => $subjectLabel,
                'batch_id' => (string) Str::uuid(),
                'metadata' => array_merge($this->buildMetadata($request), $metadata ?? []),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Activity audit log write failed', [
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMetadata(?Request $request): array
    {
        if (! $request) {
            return [];
        }

        return [
            'route' => $request->path(),
            'method' => $request->method(),
            'ip' => $request->ip(),
        ];
    }
}
