<?php
//@kiran@16032026 - Custom-created for api routes

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\LineController;
use App\Http\Controllers\Api\PartController;
use App\Http\Controllers\Api\StageController;
use App\Http\Controllers\Api\ConfigController;
use App\Http\Controllers\Api\ProductionModelController;
use App\Http\Controllers\Api\ProductionPlanningController;
use App\Http\Controllers\Api\WipLabelController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\PartCategoryController;
use App\Http\Controllers\Api\PrintingMasterController;
use App\Http\Controllers\Api\PrintingCategoryController;
use App\Http\Controllers\Api\PlanningTraceMapController;
use App\Http\Controllers\Api\PlanningScanBlockingContextController;
use App\Http\Controllers\Api\SseController;
use App\Http\Controllers\Api\MqttValidationController;
use App\Http\Controllers\Api\WipGenerateController;
use App\Http\Controllers\Api\StationValidationController;
use App\Http\Controllers\Api\LineDailyProductionReportController;
use App\Http\Controllers\Api\WipLabelUnloadController;
use App\Http\Controllers\Api\DispatchSalesOrderController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\IssueTypeController;
use App\Http\Controllers\Api\QualityController;
use App\Http\Controllers\Api\SerialNoReportController;
use App\Http\Controllers\Api\QualityReportController;
// [Kiran-Designx | 2026-07-01] Excel serial upload for excel_upload generation type models
use App\Http\Controllers\Api\CustomerLabelExcelController;
// [Kiran-Designx | 2026-06-25] Added for user-wise menu permission management
use App\Http\Controllers\Api\MenuPermissionController;
// [Kiran-Designx | 2026-08-07] Admin password gate for actions like reprint
use App\Http\Controllers\Api\AdminActionPasswordController;

Route::get('/status', function () {
    return response()->json([
        'status' => true,
        'message' => 'Trace Master API v1 running'
    ]);
});

Route::prefix('v1')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);

    // [Kiran-Designx | 2026-06-25] Lightweight session-health ping — CheckUserActive middleware returns
    // 401 immediately if the account has been disabled/deleted, triggering frontend auto-logout
    Route::get('/auth/ping', function () {
        return response()->json(['status' => true]);
    })->middleware('auth:sanctum');
    
    Route::prefix('user')->middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/create', [UserController::class, 'store']);
        Route::get('/list', [UserController::class, 'index']);
        Route::post('/update/{id}', [UserController::class, 'update']);
        Route::post('/delete/{id}', [UserController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [UserController::class, 'details']);
        Route::post('/update-profile', [UserController::class, 'updateProfile']);
        Route::post('/change-password', [UserController::class, 'changePassword']);
        Route::post('/change-status/{id}', [UserController::class, 'changeStatus']);
        // [Kiran-Designx | 2026-06-25] User-wise menu permission endpoints (admin only)
        Route::get('/{id}/menu-permissions', [MenuPermissionController::class, 'getUserMenuPermissions'])->middleware('admin');
        Route::post('/{id}/menu-permissions', [MenuPermissionController::class, 'saveUserMenuPermissions'])->middleware('admin');
    });

    // [Kiran-Designx | 2026-06-25] Master menus list — used by admin UI to build the assignment checklist
    Route::get('/menus', [MenuPermissionController::class, 'index'])->middleware('auth:sanctum', 'admin');

    Route::prefix('line')->middleware('auth:sanctum','admin')->group(function () {
        Route::get('/list', [LineController::class, 'index']);
        Route::post('/create', [LineController::class, 'store']);
        Route::post('/update/{id}', [LineController::class, 'update']);
        Route::post('/delete/{id}', [LineController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [LineController::class, 'details']);
        Route::post('/change-status/{id}', [LineController::class, 'changeStatus']);
    });

    Route::prefix('part-category')->middleware('auth:sanctum','admin')->group(function () {
        Route::get('/list',[PartCategoryController::class,'index']);
        Route::post('/create', [PartCategoryController::class, 'store']);
        Route::post('/update/{id}', [PartCategoryController::class, 'update']);
        Route::post('/delete/{id}', [PartCategoryController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [PartCategoryController::class, 'details']);
    });

    Route::prefix('part')->middleware('auth:sanctum','admin')->group(function () {
        Route::get('/list',[PartController::class,'index']);
        Route::post('/create', [PartController::class, 'store']);
        Route::post('/update/{id}', [PartController::class, 'update']);
        Route::post('/delete/{id}', [PartController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [PartController::class, 'details']);
        Route::post('/change-status/{id}', [PartController::class, 'changeStatus']);
        Route::post('/store-nomenclature', [PartController::class, 'storeNomenclature']);
    });

    Route::prefix('stage')->middleware('auth:sanctum','admin')->group(function () {
        Route::get('/list',[StageController::class,'index']);
        Route::post('/create', [StageController::class, 'store']);
        Route::post('/update/{id}', [StageController::class, 'update']);
        Route::post('/delete/{id}', [StageController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [StageController::class, 'details']);
        Route::post('/change-status/{id}', [StageController::class, 'changeStatus']);
    });

    Route::prefix('config')->middleware('auth:sanctum')->group(function () {
        Route::get('/stages',[ConfigController::class,'stages']);
        Route::get('/part-categories',[ConfigController::class,'partCategories']);
        Route::get('/parts',[ConfigController::class,'parts']);
        Route::get('/lines',[ConfigController::class,'lines']);
        Route::get('/models',[ConfigController::class,'models']);
        Route::get('/dependency-types',[ConfigController::class,'dependencyTypes']);
        Route::get('/validation-types',[ConfigController::class,'validationTypes']);
        Route::get('/scan-types',[ConfigController::class,'scanTypes']);
        Route::get('/production-planning-status',[ConfigController::class,'productionPlanningStatus']);
        Route::get('/production-plannings',[ConfigController::class,'productionPlannings']);
        Route::get('/brands',[ConfigController::class,'brands']);
        Route::get('/printing-categories',[ConfigController::class,'printingCategories']);
        Route::get('/planning-stages/{id}',[ConfigController::class,'planningStages']);
        Route::get('/nomenclature-fields',[ConfigController::class,'nomenclatureFields']);
        Route::get('/production-model-configs', [ConfigController::class, 'productionModelConfigs']);
    });

    Route::prefix('production-model')->middleware('auth:sanctum','admin')->group(function () {
        Route::post('/create', [ProductionModelController::class, 'store']);
        Route::post('/update/{id}', [ProductionModelController::class, 'update']);
        Route::post('/change-status/{id}', [ProductionModelController::class, 'changeStatus']);
        Route::post('/delete/{id}', [ProductionModelController::class, 'delete'])->middleware('can_delete');
        Route::post('/clone/{id}', [ProductionModelController::class, 'clone']);
        Route::get('/details/{id}', [ProductionModelController::class, 'details']);
        Route::get('/list',[ProductionModelController::class,'index']);
        Route::post('/upload-btw-file', [ProductionModelController::class, 'uploadBtwFile']);
        Route::get('/configure/stage/{model_stage_id}', [ProductionModelController::class, 'getStageConfiguration']);
        Route::post('/configure/stage/{model_stage_id}', [ProductionModelController::class, 'saveStageConfiguration']);
    });

    // [Kiran-Designx | 2026-07-01] Customer label Excel serial upload — excel_upload generation type
    Route::prefix('customer-label-excel')->middleware('auth:sanctum')->group(function () {
        Route::post('/upload', [CustomerLabelExcelController::class, 'upload']);
        Route::get('/stats', [CustomerLabelExcelController::class, 'stats']);
        Route::get('/serials', [CustomerLabelExcelController::class, 'serials']);
        // [Kiran-Designx | 2026-07-22] Bulk delete of unused (available) uploaded serials.
        // Uses 'admin' (not 'can_delete') so both Admin and Super Admin roles can perform this action.
        Route::post('/serials/delete', [CustomerLabelExcelController::class, 'deleteSerials'])->middleware('admin');
    });

    Route::prefix('production-planning')->middleware('auth:sanctum','admin')->group(function () {
        Route::post('/create', [ProductionPlanningController::class, 'store']);
        Route::post('/update/{id}', [ProductionPlanningController::class, 'update']);
        Route::post('/delete/{id}', [ProductionPlanningController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [ProductionPlanningController::class, 'details']);
        Route::post('/change-status/{id}', [ProductionPlanningController::class, 'changeStatus']);
        Route::post('/update-stage-status', [ProductionPlanningController::class, 'updatePlanningStageStatus']);
    });
    
    Route::prefix('production-planning')->middleware('auth:sanctum')->group(function () {
        Route::get('/stages', [ProductionPlanningController::class, 'getModelWithPlanningStages']);
        Route::get('/{production_planning_id}/operator-stages', [ProductionPlanningController::class, 'operatorStages']);
        Route::get('/list',[ProductionPlanningController::class,'index']);
    });

    Route::prefix('planning-validation')->middleware('auth:sanctum','admin')->group(function () {
        Route::get('/trace-map/{id}', [PlanningTraceMapController::class, 'getTraceMap']);
        Route::post('/trace-map/sync/{id}', [PlanningTraceMapController::class, 'syncTraceMap']);
    });

    Route::prefix('wip-label')->middleware('auth:sanctum','admin')->group(function () {
        Route::post('/create', [WipLabelController::class, 'store']);
        Route::get('/list/{production_planning_id}',[WipLabelController::class,'index']);
        Route::get('/details/{id}', [WipLabelController::class, 'details']);
        Route::post('/delete/{id}', [WipLabelController::class, 'delete']);
        Route::post('/mark-printed/{id}', [WipLabelController::class, 'markPrinted']);
    });

    Route::prefix('brand')->middleware('auth:sanctum','admin')->group(function () {
        Route::post('/create', [BrandController::class, 'store']);
        Route::post('/update/{id}', [BrandController::class, 'update']);
        Route::post('/delete/{id}', [BrandController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [BrandController::class, 'details']);
        Route::get('/list',[BrandController::class,'index']);
    });

    Route::prefix('issue-types')->middleware('auth:sanctum')->group(function () {
        Route::get('/options', [IssueTypeController::class, 'options']);
        Route::get('/', [IssueTypeController::class, 'index']);
    });
    Route::prefix('issue-types')->middleware('auth:sanctum', 'admin')->group(function () {
        Route::post('/', [IssueTypeController::class, 'store']);
        Route::get('/{id}', [IssueTypeController::class, 'show']);
        Route::put('/{id}', [IssueTypeController::class, 'update']);
        Route::delete('/{id}', [IssueTypeController::class, 'destroy'])->middleware('can_delete');
        Route::post('/{id}/toggle-status', [IssueTypeController::class, 'toggleStatus']);
    });

    Route::prefix('printing-master')->middleware('auth:sanctum','admin')->group(function () {
        Route::post('/create', [PrintingMasterController::class, 'store']);
        Route::post('/update/{id}', [PrintingMasterController::class, 'update']);
        Route::post('/delete/{id}', [PrintingMasterController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [PrintingMasterController::class, 'details']);
        Route::get('/list',[PrintingMasterController::class,'index']);
        Route::post('/store-nomenclature', [PrintingMasterController::class, 'storeNomenclature']);
    });

    Route::prefix('printing-category')->middleware('auth:sanctum','admin')->group(function () {
        Route::post('/create', [PrintingCategoryController::class, 'store']);
        Route::post('/update/{id}', [PrintingCategoryController::class, 'update']);
        Route::post('/delete/{id}', [PrintingCategoryController::class, 'delete'])->middleware('can_delete');
        Route::get('/details/{id}', [PrintingCategoryController::class, 'details']);
        Route::get('/list',[PrintingCategoryController::class,'index']);
    });

    /* WIP genated & Scanned routes */
    Route::prefix('planning-scan')->middleware('auth:sanctum')->group(function () {
        
        //This is used to generate the wip label for non mqtt wip stage on click of target quantity and generate button at frontend level scan page
        Route::post('/wip-generate', [WipGenerateController::class, 'planningGenerate']); 

        //This is used to get the generated wip labels
        Route::get('/wip-labels/{production_planning_id}', [WipGenerateController::class, 'wipLabels']);

        //This is used to scan/validate wip label based on planning and stage
        Route::post('/part-scan', [StationValidationController::class, 'partScan']); 
        
        //This is used to scan/validate part label based on planning and stage
        Route::post('/wip-scan', [StationValidationController::class, 'wipScan']);

        Route::post('/prior-label-scan', [StationValidationController::class, 'priorLabelScan']);

        //This is used to get the station checks
        Route::get('/station-checks/{production_planning_id}', [StationValidationController::class, 'stationChecks']);

        //This is used to get the blocking context (Planned vs actual and stage process scan page)
        Route::get('/context/{production_planning_id}', [PlanningScanBlockingContextController::class, 'context']);

        // MQTT print request for scan page Print / Reprint
        Route::post('/mqtt-print', [StationValidationController::class, 'mqttPrint']);

        // Manual unload from scan screen (allowed when stage setting enable it).
        Route::post('/manual-unload', [StationValidationController::class, 'manualUnload']);

        // [Kiran-Designx | 2026-08-07] Validate admin password before gated actions (e.g. reprint)
        Route::post('/admin-action-password', [AdminActionPasswordController::class, 'validatePassword']);

    });
    Route::prefix('planning-scan')->group(function () {

        //This is used to print the wip label
        Route::post('/print-action', [StationValidationController::class, 'printAction']);

        //This is used to get the sse stream
        Route::get('/sse/{production_planning_id}', [SseController::class, 'stream']);

        //This is used to send the mqtt rules
        Route::post('/send-mqtt-rules', [MqttValidationController::class, 'sendMqttRules']);

        //This is used to validate the mqtt response rules
        Route::post('/mqtt-validation', [MqttValidationController::class, 'mqttValidation']);

    });

    Route::prefix('mqtt-wip-station')->group(function () {
        //This is used to generate the wip label on click of MQTT button at hardware level
        Route::post('/generate', [WipGenerateController::class, 'mqttGenerate']); 
    });

    Route::prefix('quality')->middleware('auth:sanctum')->group(function () {
        Route::get('/lines', [QualityController::class, 'lines']);
        Route::get('/plannings', [QualityController::class, 'plannings']);
        Route::post('/scan-customer-label', [QualityController::class, 'scanCustomerLabel']);
        Route::post('/oqc-submit', [QualityController::class, 'submitOqcExcel']);
        Route::post('/elt-submit', [QualityController::class, 'submitEltExcel']);
        Route::get('/smog-hours-scans', [QualityController::class, 'smogHoursScans']);
        Route::post('/smog-hours-scan', [QualityController::class, 'submitSmogHoursScan']);
        Route::get('/smog-12-hours-scans', [QualityController::class, 'smog12HoursScans']);
        Route::post('/smog-12-hours-scan', [QualityController::class, 'submitSmog12HoursScan']);
        Route::put('/smog-hours-duration', [QualityController::class, 'updateSmogHoursDuration']);
        Route::get('/blocked-customer-serials/sample-excel', [QualityController::class, 'blockedCustomerSerialSample']);
        Route::get('/blocked-customer-serials', [QualityController::class, 'blockedCustomerSerials']);
        Route::post('/blocked-customer-serials/upload', [QualityController::class, 'uploadBlockedCustomerSerials']);
        Route::post('/blocked-customer-serials/{id}/unblock', [QualityController::class, 'unblockCustomerSerial']);
    });

    Route::prefix('reports')->middleware('auth:sanctum')->group(function () {
        Route::get('/lines/daily-production', [LineDailyProductionReportController::class, 'linesWithActivePlanning']);
        Route::get('/lines/{line_id}/model/{production_model_id}/wip-labels', [LineDailyProductionReportController::class, 'wipLabelsByModel']);
        Route::get('/lines/{line_id}/{production_planning_id}/wip-labels', [LineDailyProductionReportController::class, 'wipLabels']);
        Route::get('/wip-label/{wip_label_id}/history', [LineDailyProductionReportController::class, 'history']);
        Route::get('/repair-rework/lines', [WipLabelUnloadController::class, 'linesWithActivePlanning']);
        Route::get('/repair-rework/unloads/{unload_id}/stage-options', [WipLabelUnloadController::class, 'repairStageOptions']);
        Route::post('/repair-rework/unloads/{unload_id}', [WipLabelUnloadController::class, 'submitRepairRework']);
        Route::get('/repair-rework/lines/{line_id}/model/{production_model_id}', [WipLabelUnloadController::class, 'reportByModel']);
        Route::get('/repair-rework/lines/{line_id}/{production_planning_id}', [WipLabelUnloadController::class, 'index']);
        Route::get('/serial-no/lines', [SerialNoReportController::class, 'linesWithActivePlanning']);
        Route::get('/serial-no/data', [SerialNoReportController::class, 'reportByFilters']);
        Route::get('/serial-no/lines/{line_id}/{production_planning_id}', [SerialNoReportController::class, 'report']);
        Route::get('/serial-no/lines/{line_id}/model/{production_model_id}', [SerialNoReportController::class, 'reportByModel']);
        Route::get('/quality/smog-hours', [QualityReportController::class, 'smogHoursReport']);
        Route::get('/quality/smog-hours/detail', [QualityReportController::class, 'smogHoursDetailReport']);
        Route::get('/quality/smog-12-hours', [QualityReportController::class, 'smog12HoursReport']);
        Route::get('/quality/smog-12-hours/detail', [QualityReportController::class, 'smog12HoursDetailReport']);
        Route::get('/quality/oqc', [QualityReportController::class, 'oqcUploadReport']);
        Route::get('/quality/elt', [QualityReportController::class, 'eltUploadReport']);
        Route::get('/quality/oqc/{uploadId}/download', [QualityReportController::class, 'downloadOqcUploadExcel']);
        Route::get('/quality/elt/{uploadId}/download', [QualityReportController::class, 'downloadEltUploadExcel']);
    });

    // [Kiran-Designx | 2026-10-23] Drop admin gate so menu-assigned operators can create, scan, complete, and remove scanned labels
    Route::prefix('dispatch-sales-orders')->middleware('auth:sanctum')->group(function () {
        Route::post('/create', [DispatchSalesOrderController::class, 'store']);
        Route::post('/update/{id}', [DispatchSalesOrderController::class, 'update']);
        Route::post('/delete/{id}', [DispatchSalesOrderController::class, 'delete'])->middleware('can_delete');
        Route::post('/{id}/scan-label', [DispatchSalesOrderController::class, 'scanLabel']);
        Route::post('/{id}/complete', [DispatchSalesOrderController::class, 'complete']);
        Route::post('/{id}/items/{itemId}/delete', [DispatchSalesOrderController::class, 'deleteItem']);
    });

    Route::prefix('dispatch-sales-orders')->middleware('auth:sanctum')->group(function () {
        Route::get('/list', [DispatchSalesOrderController::class, 'index']);
        // [Kiran-Designx | 2026-08-05] Available ready-to-dispatch qty by brand (must be before /{id})
        Route::get('/available-quantities', [DispatchSalesOrderController::class, 'availableQuantities']);
        Route::get('/{id}', [DispatchSalesOrderController::class, 'show']);
    });

    Route::prefix('dashboard')->middleware('auth:sanctum')->group(function () {
        Route::get('/kpi', [DashboardController::class, 'kpi']);
        Route::get('/planning-vs-actual', [DashboardController::class, 'planningVsActual']);
    });
    
    /*end of WIP genated & Scanned routes */
});