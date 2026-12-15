<?php

namespace App\Services;

use App\Models\ProductionPlanning;
use App\Models\ProductionPlanningStage;
use App\Models\ProductionPlanningTraceMap;
use App\Models\ModelStage;
use App\Models\ModelStagePrintConfig;
use App\Models\ProductionModel;
use App\Models\PrintingMaster;
use App\Models\Line;
use App\Support\PrintStageReuseSupport;
use App\Support\ResetSerialPeriod;
use Illuminate\Support\Facades\DB;

class ProductionPlanningTraceMapService
{
    public function rebuild(int $productionPlanningId, ?int $onlyModelStageId = null): void
    {
        // [Kiran-Designx | 2026-08-11] Return quietly for missing/soft-deleted plannings (orphaned trace-map callers)
        $planning = ProductionPlanning::query()
            ->where('id', $productionPlanningId)
            ->whereNull('deleted_at')
            ->first();

        if (! $planning) {
            return;
        }

        // Avoid null relation issues when production model is soft-deleted
        // or hidden by a global scope on the relation.
        $productionModel = ProductionModel::withoutGlobalScopes()
            ->where('id', $planning->production_model_id)
            ->whereNull('deleted_at')
            ->first();

        if (!$productionModel) {
            throw new \RuntimeException('Production model not found for this planning');
        }

        $line = Line::withoutGlobalScopes()
            ->where('id', $planning->line_id)
            ->whereNull('deleted_at')
            ->first();

        // Planning rows annotate per-stage status; the model definition always comes from model_stages
        // for this production_model_id. Restricting by production_planning_stages.id would omit new
        // stages added after planning was created, so sync would never store the latest model/parts/rules.
        $planningStagesCollection = ProductionPlanningStage::query()
            ->where('production_planning_id', $planning->id)
            ->whereNull('deleted_at')
            ->get();
        $planningStages = $planningStagesCollection->keyBy('model_stage_id');

        $modelStages = ModelStage::withoutGlobalScopes()
            ->with([
                'stage' => fn($q) => $q->withoutGlobalScopes()->whereNull('stages.deleted_at'),
                'printConfigs' => fn ($q) => $q->orderBy('id')
                    ->with([
                        'printingMaster' => fn ($pmQ) => $pmQ->withoutGlobalScopes()->whereNull('printing_masters.deleted_at'),
                        'sourcePrintingMaster' => fn ($pmQ) => $pmQ->withoutGlobalScopes()->whereNull('printing_masters.deleted_at'),
                    ]),
                'parts' => fn($q) => $q->withoutGlobalScopes()
                    ->whereNull('model_stage_parts.deleted_at')
                    ->with(['part' => fn($partQ) => $partQ->withoutGlobalScopes()
                        ->whereNull('parts.deleted_at')
                        ->with(['partCategory' => fn($catQ) => $catQ->withoutGlobalScopes()])]),
                'rules',
            ])
            ->where('production_model_id', $productionModel->id)
            ->when(
                $onlyModelStageId !== null && $onlyModelStageId > 0,
                fn ($q) => $q->where('id', $onlyModelStageId)
            )
            ->whereNull('model_stages.deleted_at')
            ->orderBy('stage_sequence', 'asc')
            ->get();
        if ($modelStages->isEmpty()) {
            throw new \RuntimeException('No stages found for this production planning');
        }

        $rows = [];
        $now = now();

        foreach ($modelStages as $modelStage) {
            $planningStage = $planningStages->get($modelStage->id);
            $printConfigs = $modelStage->printConfigs;

            $commonRow = [
                'company_id' => $planning->company_id,
                'production_planning_id' => $planning->id,
                'production_planning_stage_id' => $planningStage?->id,
                'line_id' => $planning->line_id,
                'line_code' => $line?->line_code,
                'line_name' => $line?->name,
                'production_model_id' => $planning->production_model_id,
                'model_stage_id' => $modelStage->id,
                'stage_id' => $modelStage->stage_id,
                'planning_quantity' => $planning->quantity,
                'planning_starting_sequence' => $planning->starting_sequence,
                'planning_status' => $planning->status,
                'production_model_name' => $productionModel->name,
                'planning_pallet_size' => $planning->pallet_size ?? 0,
                'model_brand_id' => $productionModel->brand_id,
                'model_status' => $productionModel->status ?? 1,
                'model_material_type' => $productionModel->material_type,
                'model_base_code' => $productionModel->base_code,
                'model_erp_code' => $productionModel->erp_code,
                'model_kit_number' => $productionModel->kit_number,
                'model_inverter_code' => $productionModel->inverter_code,
                'model_ac_type_code' => $productionModel->ac_type_code,
                'model_code_rating' => $productionModel->model_code_rating,
                'model_item_no' => $productionModel->item_no,
                'model_code' => $productionModel->model_code,
                'wip_prefix' => $productionModel->wip_prefix,
                'stage_name' => $modelStage->stage?->name,
                'stage_code' => $modelStage->stage?->stage_code,
                'stage_description' => $modelStage->stage?->description,
                'stage_sequence' => $modelStage->stage_sequence ?? 0,
                'stage_url' => $modelStage->stage_url,
                'is_final_stage' => (bool) ($modelStage->is_final_stage ?? false),
                'is_wip_stage' => (bool) ($modelStage->is_wip_stage ?? false),
                'allow_manual_unload' => (bool) ($modelStage->allow_manual_unload ?? false),
                'scan_type' => (string) ($modelStage->scan_type ?? ModelStage::SCAN_TYPE_NO_SCAN),
                'planning_stage_status' => $planningStage?->status ?? 1,
                'stage_status' => $modelStage->stage?->status ?? 1,
                'stage_dependency_type' => $modelStage->stage?->dependency_type,
                'stage_validation_type' => $modelStage->stage?->validation_type,
                'stage_label_option' => $modelStage->stage?->label_option,
                'printing_category_id' => $modelStage->stage?->printing_category_id,
                'btw_file_name' => $modelStage->btw_file_name,
                'btw_file_path' => $modelStage->btw_file_path,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted' => false,
            ];

            $variants = [];
            if ($printConfigs->isEmpty()) {
                $variants[] = array_merge($commonRow, $this->traceMapFieldsForPrintConfig(null));
            } elseif ($printConfigs->count() === 1) {
                $variants[] = array_merge($commonRow, $this->traceMapFieldsForPrintConfig($printConfigs->first()));
            } else {
                foreach ($printConfigs as $pc) {
                    $variants[] = array_merge($commonRow, $this->traceMapFieldsForPrintConfig($pc));
                }
            }

            $firstVariant = $variants[0];
            $printVariantCount = count($variants);

            foreach ($modelStage->parts as $partLink) {
                $rows[] = array_merge($firstVariant, [
                    'check_type' => 'part',
                    'model_stage_part_id' => $partLink->id,
                    'part_id' => $partLink->part_id,
                    'part_category_id' => $partLink->part?->part_category_id,
                    'part_category_name' => $partLink->part?->partCategory?->name,
                    'part_name' => $partLink->part?->name,
                    'part_description' => $partLink->part?->description,
                    'part_status' => $partLink->part?->status,
                    'validation_pattern' => $partLink->validation_pattern,
                    'part_master_string' => $partLink->part?->master_string,
                    'part_erp_code' => $partLink->part?->erp_code,
                    'part_string_count' => $partLink->part?->string_count,
                    'part_model_number' => $partLink->part?->model_number,
                    'part_serial_no_logic' => $partLink->part?->serial_no_logic,
                    'part_is_serialize_rm' => $partLink->part?->is_serialize_rm,
                    'part_serial_start' => $partLink->part?->serial_start,
                    'part_serial_end' => $partLink->part?->serial_end,
                    'part_nomenclature' => $partLink->part?->nomenclature,
                    'part_nomenclature_value' => $partLink->part?->nomenclature_value,
                    'rules_json' => null,
                ]);
            }

            if ($modelStage->rules->isNotEmpty()) {
                $rulesPayload = $modelStage->rules->map(function ($rule) {
                    return [
                        'id' => (int) $rule->id,
                        'model_stage_id' => (int) $rule->model_stage_id,
                        'parameter_key' => $rule->parameter_key,
                        'rule_operator' => $rule->rule_operator,
                        'rule_value' => $rule->rule_value,
                        'rule_min_value' => $rule->rule_min_value,
                        'rule_max_value' => $rule->rule_max_value,
                    ];
                })->values()->all();

                $rows[] = array_merge($firstVariant, [
                    'check_type' => 'rule',
                    'model_stage_part_id' => null,
                    'part_id' => null,
                    'part_category_id' => null,
                    'part_category_name' => null,
                    'part_name' => null,
                    'part_description' => null,
                    'part_status' => null,
                    'validation_pattern' => null,
                    'part_master_string' => null,
                    'part_erp_code' => null,
                    'part_string_count' => null,
                    'part_model_number' => null,
                    'part_serial_no_logic' => null,
                    'part_is_serialize_rm' => null,
                    'part_serial_start' => null,
                    'part_serial_end' => null,
                    'part_nomenclature' => null,
                    'part_nomenclature_value' => null,
                    'rules_json' => json_encode([
                        'model_stage_id' => (int) $modelStage->id,
                        'rules' => $rulesPayload,
                    ]),
                ]);
            }

            $emptyRulesRow = [
                'check_type' => 'rule',
                'model_stage_part_id' => null,
                'part_id' => null,
                'part_category_id' => null,
                'part_category_name' => null,
                'part_name' => null,
                'part_description' => null,
                'part_status' => null,
                'validation_pattern' => null,
                'part_master_string' => null,
                'part_erp_code' => null,
                'part_string_count' => null,
                'part_model_number' => null,
                'part_serial_no_logic' => null,
                'part_is_serialize_rm' => null,
                'part_serial_start' => null,
                'part_serial_end' => null,
                'part_nomenclature' => null,
                'part_nomenclature_value' => null,
                'rules_json' => json_encode([
                    'model_stage_id' => (int) $modelStage->id,
                    'rules' => [],
                ]),
            ];

            if ($modelStage->parts->isEmpty() && $modelStage->rules->isEmpty()) {
                foreach ($variants as $variantRow) {
                    $rows[] = array_merge($variantRow, $emptyRulesRow);
                }
            } elseif ($printVariantCount > 1) {
                for ($i = 1; $i < $printVariantCount; $i++) {
                    $rows[] = array_merge($variants[$i], $emptyRulesRow);
                }
            }
        }

        DB::transaction(function () use ($planning, $rows, $onlyModelStageId) {
            // Keep trace-map fully in sync by replacing the planning dataset atomically.
            ProductionPlanningTraceMap::withoutGlobalScopes()
                ->where('production_planning_id', $planning->id)
                ->when(
                    $onlyModelStageId !== null && $onlyModelStageId > 0,
                    fn ($q) => $q->where('model_stage_id', $onlyModelStageId)
                )
                ->delete();
            if (! empty($rows)) {
                ProductionPlanningTraceMap::insert($this->normalizeTraceMapRowsForInsert($rows));
            }
        });
    }

    /**
     * Copy printing_master snapshot columns onto trace-map rows from each row's printing_master_id.
     */
    public function syncPrintingMasterSnapshotColumns(int $productionPlanningId): void
    {
        // [Kiran-Designx | 2026-08-11] Skip silently when planning is missing/soft-deleted
        if (! ProductionPlanning::query()->where('id', $productionPlanningId)->whereNull('deleted_at')->exists()) {
            return;
        }

        $maps = ProductionPlanningTraceMap::where('production_planning_id', $productionPlanningId)->get();
        $masterIds = $maps->pluck('printing_master_id')
            ->filter(static fn ($id) => (int) $id > 0)
            ->unique()
            ->values()
            ->all();

        $masters = $masterIds === []
            ? collect()
            : PrintingMaster::withoutGlobalScopes()
                ->withTrashed()
                ->whereIn('id', $masterIds)
                ->get()
                ->keyBy('id');

        $now = now();
        foreach ($maps as $map) {
            $pmId = (int) ($map->printing_master_id ?? 0);
            if ($pmId <= 0) {
                continue;
            }
            $pm = $masters->get($pmId);
            $map->update(array_merge(
                $this->printingMasterColumnValues($pm),
                ['updated_at' => $now]
            ));
        }
    }

    /**
     * Copy production_model snapshot columns onto trace-map rows.
     */
    public function syncProductionModelSnapshotColumns(int $productionPlanningId): void
    {
        // [Kiran-Designx | 2026-08-11] Skip silently when planning is missing/soft-deleted
        $planning = ProductionPlanning::query()
            ->where('id', $productionPlanningId)
            ->whereNull('deleted_at')
            ->first();

        if (! $planning) {
            return;
        }

        $productionModel = ProductionModel::withTrashed()
            ->where('id', (int) $planning->production_model_id)
            ->first();

        $wipPrefix = $productionModel?->wip_prefix;

        ProductionPlanningTraceMap::query()
            ->where('production_planning_id', $productionPlanningId)
            ->update([
                'wip_prefix' => $wipPrefix,
                'updated_at' => now(),
            ]);
    }

    /**
     * Bulk INSERT requires every row to expose the same columns; merge paths can omit keys
     * when a stage has no print config vs when it does.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function normalizeTraceMapRowsForInsert(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $keySet = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                $keySet[$key] = true;
            }
        }
        $keys = array_keys($keySet);
        sort($keys);

        $normalized = [];
        foreach ($rows as $row) {
            $line = [];
            foreach ($keys as $key) {
                $line[$key] = array_key_exists($key, $row) ? $row[$key] : null;
            }
            $normalized[] = $line;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function traceMapFieldsForPrintConfig(?ModelStagePrintConfig $pc): array
    {
        $snap = PrintStageReuseSupport::snapshotFieldsFromPrintConfig($pc);
        $pm = $this->resolvePrintingMasterForPrintConfig($pc);

        return array_merge([
            'printing_master_id' => $snap['printing_master_id'],
            'printing_master_nomenclature' => $pm?->nomenclature,
            'model_stage_print_config_id' => $pc?->id,
            'print_kind' => $snap['print_kind'],
            'source_model_stage_id' => $snap['source_model_stage_id'],
            'source_printing_master_id' => $snap['source_printing_master_id'],
            'serial_start_number' => $snap['serial_start_number'],
        ], $this->printingMasterColumnValues($pm));
    }

    private function resolvePrintingMasterForPrintConfig(?ModelStagePrintConfig $pc): ?PrintingMaster
    {
        if (! $pc) {
            return null;
        }

        if ($pc->isReusePreviousStageLabel()) {
            $relation = $pc->relationLoaded('sourcePrintingMaster')
                ? $pc->getRelation('sourcePrintingMaster')
                : null;
            if ($relation instanceof PrintingMaster) {
                return $relation;
            }

            $id = (int) ($pc->source_printing_master_id ?? 0);
            if ($id <= 0) {
                return null;
            }

            return PrintingMaster::withoutGlobalScopes()
                ->withTrashed()
                ->find($id);
        }

        $relation = $pc->relationLoaded('printingMaster') ? $pc->getRelation('printingMaster') : null;
        if ($relation instanceof PrintingMaster) {
            return $relation;
        }

        $id = (int) ($pc->printing_master_id ?? 0);
        if ($id <= 0) {
            return null;
        }

        return PrintingMaster::withoutGlobalScopes()
            ->withTrashed()
            ->find($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function printingMasterColumnValues(?PrintingMaster $printingMaster): array
    {
        if (! $printingMaster) {
            return [
                'name' => null,
                'factory_code' => null,
                'location_code' => null,
                'year' => null,
                'year_alphabet' => null,
                'month' => null,
                'month_alphabet' => null,
                'week' => null,
                'week_alphabet' => null,
                'day' => null,
                'serial_limit' => null,
                'reset_serial' => null,
                'special_character' => null,
            ];
        }

        return [
            'name' => $printingMaster->name,
            'factory_code' => $printingMaster->factory_code,
            'location_code' => $printingMaster->location_code,
            'year' => $printingMaster->year,
            'year_alphabet' => $printingMaster->year_alphabet,
            'month' => $printingMaster->month,
            'month_alphabet' => $printingMaster->month_alphabet,
            'week' => $printingMaster->week,
            'week_alphabet' => $printingMaster->week_alphabet,
            'day' => $printingMaster->day,
            'serial_limit' => $printingMaster->serial_limit,
            'reset_serial' => ResetSerialPeriod::forStorage($printingMaster->reset_serial),
            'special_character' => $printingMaster->special_character,
        ];
    }
}
