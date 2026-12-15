<!--
============================================================
Author : Kiran-Designx
Date : 2026-07-20
Description : Core business rules — WIP journey, scans, MQTT,
              quality, unload/repair, and dispatch constraints.
============================================================
-->

# Business Rules

**Last verified against codebase:** 2026-07-20.

Primary homes: `WipLabelJourneyService`, `PlanningStageCompletionService`, `StationValidationController`, `MqttValidationController`, `QualityService`, `CustomerLabelBlockService`, `DispatchSalesOrderService`. Controllers should not re-implement these ad hoc.

## 1. Company isolation

- Authenticated users have `company_id`.
- Models with `CompanyScope` auto-filter (see [DATABASE.md](./DATABASE.md) list).
- WIP journey tables are **not** globally CompanyScoped — queries must filter by planning / explicit columns.

## 2. Roles & permissions

| Rule | Evidence |
|------|----------|
| Admin masters | `AdminMiddleware`: role 1 or 2 |
| Deletes | `can_delete` + `config/role_permissions.php` (`delete_role_ids`; default Super Admin only) |
| Operator menus | Frontend `AppSidebar` + backend `menus` / `user_menu_permissions` |
| Session kill | `CheckUserActive` on API stack → 401 |

## 3. Production model & stages

- Ordered by `model_stages.stage_sequence`.
- Flags: `is_wip_stage`, `is_final_stage`, `allow_manual_unload`.
- Scan: `scan_type` constants + `model_stage_scan_types` rows.
- MQTT: `stage_validation_rules` + `mqtt_validation_type` (`manual` \| `automatic`).
- Print: `model_stage_print_configs` / printing masters; print checks may create/link `customer_labels`.
- `customer_serial_generation_type`: includes `excel_upload` (Excel APIs) vs other/standard generation — exact enum set beyond `excel_upload` usage should be confirmed in model/UI validators before documenting more values.

## 4. Planning & trace map

- Trace map sync: `POST /planning-validation/trace-map/sync/{id}` (admin).
- Runtime station logic should use trace maps, not only live model stages.
- Planning **stage** statuses: 0 In-active, 1 Active, 2 Completed, 3 Paused (`ProductionPlanningStage::statuslist`).
- Planning **header** statuses: 0–3 named in `ProductionPlanning::statuslist`; validation also allows `4` (Stop mentioned in controller comments only — not in `statuslist`).

Only one **Active (1)** planning per constraints enforced in `ProductionPlanningController::changeStatus` (see that method for exact uniqueness rules).

## 5. WIP generation

- UI: `POST /planning-scan/wip-generate` (sanctum) → `WipGenerateController::planningGenerate`.
- Hardware: `POST /mqtt-wip-station/generate` → `WipGenerateController::mqttGenerate`.
- Generation creates WIP rows and initializes journey histories/checks via journey/station-check services.
- `wip_code` uniqueness + soft-delete archive strategy (see `WipLabel` model / migrations).

## 6. Journey & checklist

- Per WIP × model_stage: histories + `wip_label_stage_checks`.
- Statuses: pending (0), in progress (1), passed (2), failed (3), bypass (4).
- Pass-equivalent for completion: **2 or 4** (`WipLabelStageCheck::isPassEquivalent`).
- `WipLabelChecklistReadinessService` can block MQTT/scan until checklist ready.
- Attempts: `wip_label_stage_check_attempts`.

### Prior-stage guard (verified)

`WipLabelJourneyService::resolveEarliestIncompleteActiveModelStageForLabel`:

- Considers prior model stages with **lower** `stage_sequence`
- Only stages that are **Active** on the planning (`production_planning_stages.status = 1`)
- Skips stages with no generated checks
- Blocks when required checks are not all pass-equivalent

There is **no “MRP” string/domain object** in backend PHP — prior incomplete **print** (and other) checks are covered by the generic incomplete-check rule, not a separate MRP module.

### Primary check type resolution

`WipLabelStageCheckTypeResolver` chooses among `wip_generate`, `wip_scan`, and `previous_label_scan` from model stage / scan-type / print-config context.

## 7. Station scans

| API | Verified controller method |
|-----|----------------------------|
| `POST .../wip-scan` | `StationValidationController::wipScan` |
| `POST .../prior-label-scan` | `priorLabelScan` (matches prior print `actual_value` / previous_label_scan checks) |
| `POST .../part-scan` | `partScan` |
| `POST .../manual-unload` | `manualUnload` (requires stage allow_manual_unload) |
| `POST .../mqtt-print` | `mqttPrint` |
| `GET .../context/{id}` | `PlanningScanBlockingContextController::context` |
| `GET .../station-checks/{id}` | `stationChecks` |

Exact validation error messages and edge cases: read the controller methods.

## 8. Stage & planning completion

- `PlanningStageCompletionService` evaluates required checks.
- SSE can emit `stage_completed` when completion is detected.
- Inactive planning stages: journey service removes/skips checks for inactive model stages when rebuilding.

## 9. Quality

| Flow | Controller methods (QualityController) |
|------|----------------------------------------|
| Lines / plannings | `lines`, `plannings` (optional `check_type` query) |
| Customer label scan | `scanCustomerLabel` |
| OQC / ELT Excel | `submitOqcExcel`, `submitEltExcel` |
| Smog 6h / 12h | list + submit + `updateSmogHoursDuration` |
| Block / unblock serials | sample download, list, upload, unblock |

Blocked serial behavior in **downstream** scan/dispatch paths: implementers must follow call sites of block flags on `customer_labels` — do not assume every endpoint checks blocks without reading that path.

## 10. Repair / rework

`WipLabelUnloadController`: list unloads, stage options, submit repair with `reload_model_stage_ids` + remark.

## 11. Dispatch

`DispatchSalesOrderService` / controller: create/update/delete (admin), scan customer label, complete, delete item. Soft deletes exist on order tables (migration).

## 12. Customer label Excel serials

For `customer_serial_generation_type = excel_upload`: upload/stats/serials under `/customer-label-excel/*`.  
Consumption during generate/print: see upload service + print/generate call sites (do not assume every print path consumes Excel serials).

## 13. Invariants (do not break)

1. Do not skip `resolveEarliestIncompleteActiveModelStageForLabel` guards on scan paths that use them.
2. Treat status 2 and 4 as pass-equivalent; never treat 3 as complete.
3. Prefer trace-map config for active planning runtime.
4. MQTT print after DB commit of label/checks.
5. Preserve WIP code uniqueness + archive soft-delete behavior.
6. Do not activate SAP-required constraints while SAP is unwired.

## Where to look

| Concern | Primary home |
|---------|----------------|
| Journey / prior incomplete | `WipLabelJourneyService` |
| Completion | `PlanningStageCompletionService` |
| Scans / print / unload | `StationValidationController` |
| MQTT | `MqttValidationController`, `MqttStageChecksService` |
| Quality / block | `QualityService`, `CustomerLabelBlockService` |
| Trace map | `ProductionPlanningTraceMapService` |
| Dispatch | `DispatchSalesOrderService` |

## Explicitly unverified in this doc

- Full matrix of which scan endpoints always invoke the prior-stage guard (read each method).
- Every quality `check_type` string value accepted by APIs.
- Business meaning of planning status `4` beyond controller validation/`Stop` comments.
