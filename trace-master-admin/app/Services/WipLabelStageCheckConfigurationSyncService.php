<?php

namespace App\Services;

use App\Models\ModelStagePart;
use App\Models\ModelStagePrintConfig;
use App\Models\WipLabelStageCheck;
use App\Support\WipPrintStageCheckKeys;

class WipLabelStageCheckConfigurationSyncService
{
    public function prunePendingChecksForModelStage(int $modelStageId): void
    {
        $this->prunePendingPartChecks($modelStageId);
        $this->prunePendingPrintChecks($modelStageId);
    }

    private function prunePendingPartChecks(int $modelStageId): void
    {
        $validPartIds = ModelStagePart::query()
            ->where('model_stage_id', $modelStageId)
            ->pluck('part_id')
            ->map(static fn (int $id) => (int) $id)
            ->values()
            ->all();

        $query = WipLabelStageCheck::query()
            ->where('model_stage_id', $modelStageId)
            ->where('check_type', 'part')
            ->where('status', WipLabelStageCheck::STATUS_PENDING);

        if ($validPartIds !== []) {
            $query->whereNotIn('part_id', $validPartIds);
        }

        $query->delete();
    }

    private function prunePendingPrintChecks(int $modelStageId): void
    {
        $printConfigs = ModelStagePrintConfig::query()
            ->where('model_stage_id', $modelStageId)
            ->orderBy('id')
            ->get()
            ->map(static fn (ModelStagePrintConfig $printConfig) => (object) [
                'model_stage_print_config_id' => $printConfig->id,
                'printing_master_id' => $printConfig->printing_master_id,
            ]);

        $validReferenceKeys = WipPrintStageCheckKeys::expectedPrintReferenceKeys(
            $modelStageId,
            $printConfigs
        );

        $query = WipLabelStageCheck::query()
            ->where('model_stage_id', $modelStageId)
            ->where('check_type', 'print')
            ->where('status', WipLabelStageCheck::STATUS_PENDING);

        if ($validReferenceKeys !== []) {
            $query->whereNotIn('reference_key', $validReferenceKeys);
        }

        $query->delete();
    }
}
