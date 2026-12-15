<?php

namespace App\Observers;

use App\Models\ModelStagePart;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStageScanType;
use App\Models\StageValidationRule;
use App\Services\StageConfigSyncService;

class ModelStageConfigObserver
{
    public function __construct(
        protected StageConfigSyncService $stageConfigSyncService
    ) {
    }

    public function saved(ModelStagePart|ModelStageScanType|ModelStagePrintConfig|StageValidationRule $model): void
    {
        $this->sync((int) ($model->model_stage_id ?? 0));
    }

    public function deleted(ModelStagePart|ModelStageScanType|ModelStagePrintConfig|StageValidationRule $model): void
    {
        $this->sync((int) ($model->model_stage_id ?? 0));
    }

    public function restored(ModelStagePart|ModelStageScanType|ModelStagePrintConfig|StageValidationRule $model): void
    {
        $this->sync((int) ($model->model_stage_id ?? 0));
    }

    public function forceDeleted(ModelStagePart|ModelStageScanType|ModelStagePrintConfig|StageValidationRule $model): void
    {
        $this->sync((int) ($model->model_stage_id ?? 0));
    }

    private function sync(int $modelStageId): void
    {
        if ($modelStageId <= 0) {
            return;
        }
        $this->stageConfigSyncService->syncAll($modelStageId);
    }
}
