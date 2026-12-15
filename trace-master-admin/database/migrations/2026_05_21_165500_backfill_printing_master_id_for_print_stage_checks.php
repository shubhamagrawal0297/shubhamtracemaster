<?php

use App\Support\WipPrintStageCheckKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $targets = DB::table('wip_label_stage_checks')
            ->where('check_type', 'print')
            ->whereNull('printing_master_id')
            ->whereNull('deleted_at')
            ->select(['id', 'production_planning_id', 'model_stage_id', 'reference_key'])
            ->orderBy('id')
            ->get();

        if ($targets->isEmpty()) {
            return;
        }

        $traceCache = [];
        $stationCache = [];

        foreach ($targets as $row) {
            $planningId = (int) ($row->production_planning_id ?? 0);
            $modelStageId = (int) ($row->model_stage_id ?? 0);
            $referenceKey = (string) ($row->reference_key ?? '');
            if ($planningId <= 0 || $modelStageId <= 0 || $referenceKey === '') {
                continue;
            }

            $cacheKey = $planningId . ':' . $modelStageId;
            if (! array_key_exists($cacheKey, $traceCache)) {
                $traceCache[$cacheKey] = DB::table('production_planning_trace_maps')
                    ->where('production_planning_id', $planningId)
                    ->where('model_stage_id', $modelStageId)
                    ->orderBy('id')
                    ->get([
                        'model_stage_print_config_id',
                        'printing_master_id',
                        'print_kind',
                        'source_model_stage_id',
                        'source_printing_master_id',
                    ]);
            }

            if (! array_key_exists($cacheKey, $stationCache)) {
                $stationMap = [];
                $stations = WipPrintStageCheckKeys::expectedPrintStations($modelStageId, $traceCache[$cacheKey]);
                foreach ($stations as $station) {
                    $ref = (string) ($station['reference_key'] ?? '');
                    if ($ref === '') {
                        continue;
                    }
                    $pmId = isset($station['printing_master_id'])
                        ? (int) $station['printing_master_id']
                        : 0;
                    if ($pmId > 0) {
                        $stationMap[$ref] = $pmId;
                    }
                }
                $stationCache[$cacheKey] = $stationMap;
            }

            $printingMasterId = (int) ($stationCache[$cacheKey][$referenceKey] ?? 0);
            if ($printingMasterId <= 0) {
                continue;
            }

            DB::table('wip_label_stage_checks')
                ->where('id', (int) $row->id)
                ->update([
                    'printing_master_id' => $printingMasterId,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // No-op: do not nullify historical data.
    }
};
