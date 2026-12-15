<?php

namespace App\Repositories;

use App\Models\ProductionModel;
use App\Models\ModelStage;
use App\Models\ModelStagePart;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStageScanType;
use App\Models\StageValidationRule;
use App\Services\StageConfigSyncService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductionModelRepository
{
    public function createProductionModel($request, $user)
    {
        // [Kiran-Designx | 2026-07-01] Added customer_serial_generation_type to support excel-upload serial flow
        // [Kiran-Designx | 2026-08-11] Persist ELT excel cell columns on create (were only saved on update)
        return ProductionModel::create([
            'company_id'   => $user->company_id,
            'name'         => $request->name,
            'brand_id'     => $request->brand_id,
            'status'       => 1,
            'base_code'    => $request->base_code,
            'erp_code'     => $request->erp_code,
            'kit_number'   => $request->kit_number,
            'inverter_code'=> $request->inverter_code,
            'ac_type_code' => $request->ac_type_code,
            'model_code_rating' => $request->model_code_rating,
            'item_no' => $request->item_no,
            'model_code' => $request->model_code,
            'wip_prefix' => $request->wip_prefix,
            'excel_serial_number_cell' => $request->excel_serial_number_cell,
            'excel_defect_rate_cell' => $request->excel_defect_rate_cell,
            'elt_excel_serial_number_cell' => $request->elt_excel_serial_number_cell,
            'elt_excel_defect_rate_cell' => $request->elt_excel_defect_rate_cell,
            'material_type'=> $request->material_type,
            'customer_serial_generation_type' => $request->input('customer_serial_generation_type', 'standard'),
        ]);
    }

    public function updateProductionModel($request, $id)
    {
        $model = ProductionModel::find($id);

        if (!$model) {
            return null;
        }

        // [Kiran-Designx | 2026-07-01] Added customer_serial_generation_type to support excel-upload serial flow
        $model->update($request->only([
            'name',
            'brand_id',
            'base_code',
            'erp_code',
            'kit_number',
            'inverter_code',
            'ac_type_code',
            'model_code_rating',
            'item_no',
            'model_code',
            'wip_prefix',
            'excel_serial_number_cell',
            'excel_defect_rate_cell',
            'elt_excel_serial_number_cell',
            'elt_excel_defect_rate_cell',
            'material_type',
            'customer_serial_generation_type',
        ]));

        return $model;
    }

    public function createStage($modelId, $stage, $user, $index)
    {
        $sequence = isset($stage['stage_sequence']) && (int) $stage['stage_sequence'] > 0
            ? (int) $stage['stage_sequence']
            : ($index + 1);
        $isFinal = !empty($stage['is_final_stage']) || !empty($stage['is_last_stage']);
        $isWip = !empty($stage['is_wip_stage']);
        $modelStage = ModelStage::create([
            'company_id'          => $user->company_id,
            'production_model_id' => $modelId,
            'stage_id'            => $stage['stage_id'],
            'stage_sequence'      => $sequence,
            'is_final_stage'      => $isFinal ? 1 : 0,
            'is_wip_stage'        => $isWip ? 1 : 0,
            'scan_type'           => $isWip ? ModelStage::SCAN_TYPE_NO_SCAN : ModelStage::SCAN_TYPE_WIP_SCAN,
        ]);

        return $modelStage;
    }

    public function syncStages($modelId, $stages, $user)
    {
        $incomingStageIds = [];

        // Reset all stages is_final_stage to false before syncing
        ModelStage::where('company_id', $user->company_id)
            ->where('production_model_id', $modelId)
            ->update(['is_final_stage' => 0]);

        foreach ($stages as $index => $stage) {

            $isWip = !empty($stage['is_wip_stage']);
            $isFinal = !empty($stage['is_final_stage']) || !empty($stage['is_last_stage']);
            $sequence = isset($stage['stage_sequence']) && (int) $stage['stage_sequence'] > 0
                ? (int) $stage['stage_sequence']
                : ($index + 1);

            // [Kiran-Designx | 2026-08-11] Option A: on existing stages only update sequence/WIP/final —
            // never rewrite scan_type on model header save (Configure owns scan_type).
            $modelStage = ModelStage::where('company_id', $user->company_id)
                ->where('production_model_id', $modelId)
                ->where('stage_id', $stage['stage_id'])
                ->first();

            if ($modelStage) {
                $modelStage->update([
                    'stage_sequence' => $sequence,
                    'is_final_stage' => $isFinal ? 1 : 0,
                    'is_wip_stage'   => $isWip ? 1 : 0,
                ]);
            } else {
                $modelStage = ModelStage::create([
                    'company_id'          => $user->company_id,
                    'production_model_id' => $modelId,
                    'stage_id'            => $stage['stage_id'],
                    'stage_sequence'      => $sequence,
                    'is_final_stage'      => $isFinal ? 1 : 0,
                    'is_wip_stage'        => $isWip ? 1 : 0,
                    'scan_type'           => $isWip ? ModelStage::SCAN_TYPE_NO_SCAN : ModelStage::SCAN_TYPE_WIP_SCAN,
                ]);
            }

            $incomingStageIds[] = $modelStage->id;
        }

        $staleStageIds = ModelStage::where('company_id', $user->company_id)
            ->where('production_model_id', $modelId)
            ->whereNotIn('id', $incomingStageIds)
            ->pluck('id');

        if ($staleStageIds->isNotEmpty()) {
            ModelStagePart::whereIn('model_stage_id', $staleStageIds)->delete();
            StageValidationRule::whereIn('model_stage_id', $staleStageIds)->delete();
            ModelStagePrintConfig::whereIn('model_stage_id', $staleStageIds)->delete();
            ModelStageScanType::whereIn('model_stage_id', $staleStageIds)->delete();
        }

        ModelStage::where('company_id', $user->company_id)
            ->where('production_model_id', $modelId)
            ->whereNotIn('id', $incomingStageIds)
            ->delete();
    }

    public function syncStageRules($stageId, $rules)
    {
        $rules = $this->normalizeStageRulesInput($rules);

        if ($rules === []) {
            StageValidationRule::where('model_stage_id', $stageId)->delete();
            $this->runStageConfigSync((int) $stageId);

            return;
        }

        $incomingRuleIds = [];

        foreach ($rules as $rule) {
            $isBetween = ($rule['rule_operator'] ?? '') === 'between';

            $stageRule = StageValidationRule::updateOrCreate(
                [
                    'model_stage_id' => $stageId,
                    'parameter_key'  => $rule['parameter_key'],
                ],
                [
                    'rule_operator'  => $rule['rule_operator'],
                    'rule_value'     => $isBetween ? null : ($rule['rule_value'] ?? null),
                    'rule_min_value' => $isBetween ? ($rule['rule_min_value'] ?? null) : null,
                    'rule_max_value' => $isBetween ? ($rule['rule_max_value'] ?? null) : null,
                ]
            );

            $incomingRuleIds[] = $stageRule->id;
        }

        StageValidationRule::where('model_stage_id', $stageId)
            ->whereNotIn('id', $incomingRuleIds)
            ->delete();

        $this->runStageConfigSync((int) $stageId);
    }

    /**
     * Accept rules as array, Collection, JSON string, or placeholder rows (e.g. [{}]);
     * only rows with a non-empty parameter_key are persisted — otherwise treat as "no rules".
     *
     * @param  mixed  $rules
     * @return array<int, array<string, mixed>>
     */
    private function normalizeStageRulesInput($rules): array
    {
        if ($rules instanceof Collection) {
            $rules = $rules->values()->all();
        }

        if (is_string($rules)) {
            $trimmed = trim($rules);
            if ($trimmed === '' || strtolower($trimmed) === 'null') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            $rules = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($rules)) {
            return [];
        }

        $out = [];
        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $parameterKey = isset($rule['parameter_key']) ? trim((string) $rule['parameter_key']) : '';
            if ($parameterKey === '') {
                continue;
            }

            $rule['parameter_key'] = $parameterKey;
            $out[] = $rule;
        }

        return $out;
    }

    public function syncStageParts($stageId, $parts, $user)
    {
        $incomingPartIds = [];

        foreach ($parts as $part) {

            $alternatePartId = ! empty($part['alternate_part_id'])
                ? (int) $part['alternate_part_id']
                : null;

            $stagePart = ModelStagePart::updateOrCreate(
                [
                    'company_id'     => $user->company_id,
                    'model_stage_id' => $stageId,
                    'part_id'        => $part['part_id'],
                ],
                [
                    'alternate_part_id' => $alternatePartId,
                ]
            );

            $incomingPartIds[] = $stagePart->id;
        }

        ModelStagePart::where('company_id', $user->company_id)
            ->where('model_stage_id', $stageId)
            ->whereNotIn('id', $incomingPartIds)
            ->delete();

        $this->runStageConfigSync((int) $stageId);
    }

    public function deleteAllStages($modelId, $user)
    {
        $stageIds = ModelStage::where('production_model_id', $modelId)
            ->where('company_id', $user->company_id)
            ->pluck('id');

        ModelStagePart::whereIn('model_stage_id', $stageIds)->delete();
        StageValidationRule::whereIn('model_stage_id', $stageIds)->delete();
        ModelStagePrintConfig::whereIn('model_stage_id', $stageIds)->delete();
        ModelStageScanType::whereIn('model_stage_id', $stageIds)->delete();

        ModelStage::where('production_model_id', $modelId)
            ->where('company_id', $user->company_id)
            ->delete();
    }

    public function createStagePart($stageId, $part, $user)
    {
        return ModelStagePart::create([
            'company_id'     => $user->company_id,
            'model_stage_id' => $stageId,
            'part_id'        => $part['part_id'],
            'alternate_part_id' => ! empty($part['alternate_part_id'])
                ? (int) $part['alternate_part_id']
                : null,
        ]);
    }

    public function getProductionModels($request)
    {
        $search = $request->search;
        $limit  = $request->limit ?? 10;
        $offset = $request->offset ?? 0;

        $query = ProductionModel::with([
            'stages.stage:id,name,status,dependency_type,validation_type',
            'stages.parts.part:id,name,status,validation_type',
            'stages.parts.alternatePart:id,name,status,validation_type',
            'stages.rules',
            'stages.printConfigs.printingMaster',
            'stages.printConfigs.sourcePrintingMaster',
            'stages.stageScanTypes.printingMaster',
            'brand:id,name'
        ])
        ->when($search, function ($q) use ($search) {
            $q->where(function ($sub) use ($search) {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', $search);
            });
        });

        $total = $query->count();

        $models = $query->orderBy('id', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();

        return [
            'total'  => $total,
            'offset' => (int) $offset,
            'limit'  => (int) $limit,
            'models' => $models
        ];
    }

    public function getProductionModel($id)
    {
        return ProductionModel::with([
            'stages.stage',
            'stages.parts.part',
            'stages.parts.alternatePart',
            'stages.rules',
            'stages.printConfigs.printingMaster',
            'stages.printConfigs.sourcePrintingMaster',
            'stages.stageScanTypes',
        ])->find($id);
    }

    public function deleteProductionModel($id)
    {
        DB::beginTransaction();

        try {
            $model = ProductionModel::find($id);

            if (!$model) {
                return false;
            }

            // Get all model stages (including soft delete support)
            $stages = ModelStage::where('production_model_id', $id)->get();

            if ($stages->isNotEmpty()) {

                $stageIds = $stages->pluck('id');

                StageValidationRule::whereIn('model_stage_id', $stageIds)->delete();

                ModelStagePart::whereIn('model_stage_id', $stageIds)->delete();

                ModelStagePrintConfig::whereIn('model_stage_id', $stageIds)->delete();

                ModelStageScanType::whereIn('model_stage_id', $stageIds)->delete();

                // Delete model stages
                ModelStage::whereIn('id', $stageIds)->delete();
            }

            // Finally delete production model
            $model->delete();

            DB::commit();

            return true;

        } catch (\Exception $e) {
            DB::rollBack();
            return false;
        }
    }

    /**
     * @param  mixed  $rawConfigs
     */
    public function replaceStagePrintConfigs(int $modelStageId, $rawConfigs, bool $limitToSingleRowForWip = false): void
    {
        ModelStagePrintConfig::query()->where('model_stage_id', $modelStageId)->delete();

        $configs = $this->normalizePrintConfigsInput($rawConfigs);
        if ($limitToSingleRowForWip && count($configs) > 1) {
            $configs = array_slice($configs, 0, 1);
        }
        if ($configs === []) {
            $this->runStageConfigSync($modelStageId);
            return;
        }

        $now = now();
        $rows = [];
        foreach ($configs as $config) {
            $rows[] = [
                'model_stage_id' => $modelStageId,
                'print_kind' => $config['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL,
                'serial_start_number' => $config['serial_start_number'],
                'printing_master_id' => $config['printing_master_id'],
                'source_model_stage_id' => $config['source_model_stage_id'] ?? null,
                'source_printing_master_id' => $config['source_printing_master_id'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        ModelStagePrintConfig::query()->insert($rows);
        $this->runStageConfigSync($modelStageId);
    }

    /**
     * @param  mixed  $raw
     * @return array<int, array<string, mixed>>
     */
    private function normalizePrintConfigsInput($raw): array
    {
        if ($raw instanceof Collection) {
            $raw = $raw->values()->all();
        }

        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }

            $printKind = strtolower(trim((string) ($row['print_kind'] ?? ModelStagePrintConfig::PRINT_KIND_NEW_LABEL)));
            if (! in_array($printKind, [ModelStagePrintConfig::PRINT_KIND_NEW_LABEL, ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL], true)) {
                $printKind = ModelStagePrintConfig::PRINT_KIND_NEW_LABEL;
            }

            if ($printKind === ModelStagePrintConfig::PRINT_KIND_PREVIOUS_STAGE_LABEL) {
                $srcStage = (int) ($row['source_model_stage_id'] ?? $row['source_stage_id'] ?? 0);
                $srcPm = (int) ($row['source_printing_master_id'] ?? 0);
                if ($srcStage <= 0 || $srcPm <= 0) {
                    continue;
                }
                $out[] = [
                    'print_kind' => $printKind,
                    'printing_master_id' => null,
                    'serial_start_number' => null,
                    'source_model_stage_id' => $srcStage,
                    'source_printing_master_id' => $srcPm,
                ];

                continue;
            }

            $pm = $row['printing_master_id'] ?? null;
            if ($pm === '' || $pm === null) {
                continue;
            }

            $pmId = (int) $pm;
            if ($pmId <= 0) {
                continue;
            }

            $out[] = [
                'print_kind' => ModelStagePrintConfig::PRINT_KIND_NEW_LABEL,
                'serial_start_number' => $this->normalizeSerialStartInput($row['serial_start_number'] ?? '1'),
                'printing_master_id' => $pmId,
                'source_model_stage_id' => null,
                'source_printing_master_id' => null,
            ];
        }

        return $out;
    }

    private function normalizeSerialStartInput(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '1';
        }
        $s = trim((string) $value);
        if ($s === '') {
            return '1';
        }
        if (preg_match('/^\d+$/', $s)) {
            return $s;
        }
        $digits = preg_replace('/\D/', '', $s) ?? '';

        return $digits !== '' ? $digits : '1';
    }

    /**
     * Keep model_stages.scan_type aligned with trace-map snapshots for legacy consumers.
     *
     * @param  array<int, mixed>  $scanTypesPayload
     */
    private function deriveLegacyScanTypeFromScanTypesPayload(array $scanTypesPayload): string
    {
        $hasPreviousStageLabel = false;
        $hasNoScanRow = false;

        foreach ($scanTypesPayload as $row) {
            if (! is_array($row)) {
                continue;
            }
            $kind = strtolower(trim((string) ($row['scan_kind'] ?? '')));
            if ($kind === ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL) {
                $hasPreviousStageLabel = true;
            }
            if ($kind === ModelStageScanType::KIND_NO_SCAN) {
                $hasNoScanRow = true;
            }
        }

        // Only prior-stage label scans (no explicit "No scan" row): do not force legacy wip_scan.
        // Otherwise the journey adds a mandatory WIP scan step on top of the configured prior-label row.
        if ($hasPreviousStageLabel && ! $hasNoScanRow) {
            return ModelStage::SCAN_TYPE_NO_SCAN;
        }

        return $hasPreviousStageLabel ? ModelStage::SCAN_TYPE_WIP_SCAN : ModelStage::SCAN_TYPE_NO_SCAN;
    }

    /**
     * @param  array<int, mixed>  $scanTypesPayload
     */
    private function replaceModelStageScanTypes(int $modelStageId, array $scanTypesPayload, int $currentStageSequence, int $productionModelId): void
    {
        ModelStageScanType::where('model_stage_id', $modelStageId)->delete();

        $allowedPmBySource = $this->allowedPrintingMastersBySourceModelStageId($productionModelId, $currentStageSequence);

        $now = now();
        $sort = 0;
        foreach ($scanTypesPayload as $row) {
            if (! is_array($row)) {
                continue;
            }
            $kind = strtolower(trim((string) ($row['scan_kind'] ?? ModelStageScanType::KIND_NO_SCAN)));
            if (! in_array($kind, [ModelStageScanType::KIND_NO_SCAN, ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL], true)) {
                continue;
            }
            if ($kind === ModelStageScanType::KIND_NO_SCAN) {
                ModelStageScanType::create([
                    'model_stage_id' => $modelStageId,
                    'printing_master_id' => null,
                    'source_model_stage_id' => null,
                    'scan_kind' => ModelStageScanType::KIND_NO_SCAN,
                    'sort_order' => $sort++,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                continue;
            }

            $pmId = (int) ($row['printing_master_id'] ?? 0);
            $srcId = (int) ($row['source_model_stage_id'] ?? 0);
            if ($pmId <= 0 || $srcId <= 0) {
                continue;
            }
            $allowed = $allowedPmBySource[$srcId] ?? [];
            if (! in_array($pmId, $allowed, true)) {
                continue;
            }

            ModelStageScanType::create([
                'model_stage_id' => $modelStageId,
                'printing_master_id' => $pmId,
                'source_model_stage_id' => $srcId,
                'scan_kind' => ModelStageScanType::KIND_PREVIOUS_STAGE_LABEL,
                'sort_order' => $sort++,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->runStageConfigSync($modelStageId);
    }

    private function runStageConfigSync(int $modelStageId): void
    {
        if ($modelStageId <= 0) {
            return;
        }

        /** @var StageConfigSyncService $sync */
        $sync = app(StageConfigSyncService::class);
        $sync->syncScanType($modelStageId);
        $sync->syncParts($modelStageId);
        $sync->syncMqtt($modelStageId);
        $sync->syncPrint($modelStageId);
    }

    /**
     * @return array<int, array<int>>
     */
    private function allowedPrintingMastersBySourceModelStageId(int $productionModelId, int $currentStageSequence): array
    {
        $stages = ModelStage::withoutGlobalScopes()
            ->where('production_model_id', $productionModelId)
            ->whereNull('deleted_at')
            ->with(['printConfigs'])
            ->orderBy('stage_sequence')
            ->get();

        $out = [];
        foreach ($stages as $st) {
            if ((int) $st->stage_sequence >= $currentStageSequence) {
                continue;
            }
            $ids = [];
            foreach ($st->printConfigs as $pc) {
                $pm = (int) ($pc->printing_master_id ?? 0);
                if ($pm > 0) {
                    $ids[] = $pm;
                }
            }
            $out[(int) $st->id] = array_values(array_unique($ids));
        }

        return $out;
    }
}