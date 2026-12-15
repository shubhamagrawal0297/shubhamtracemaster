<!--
============================================================
Author : Kiran-Designx
Date : 2026-07-20
Description : Database domain model for TraceMaster — key
              tables, relationships, and status conventions.
============================================================
-->

# Database

**Last verified against codebase:** 2026-07-20.  
Schema source of truth: `database/migrations/` + Eloquent models. This doc is a domain map, not a full column dump.

## Tenancy & identity

| Table / model | Purpose |
|---------------|---------|
| `companies` | Tenant. Migration adds plant code for SAP (`2026_07_13_130000_add_plant_code_to_companies_table`). |
| `users` | Sanctum users; `company_id`, `role_id`, status |
| `roles` | Role catalog |
| `user_line_mappings` | User ↔ line mapping |
| `menus` / `user_menu_permissions` | Menu keys for operator sidebar filtering |

## Masters

| Table | Notes |
|-------|-------|
| `lines` | Includes `line_code` (MQTT topics) |
| `brands` | |
| `part_categories` / `parts` | Nomenclature fields on parts. Migration adds `is_sap_part`; **`Part::$fillable` does not currently include `is_sap_part`** |
| `stages` | Includes `stage_code`, validation/dependency types |
| `printing_categories` / `printing_masters` | Label / nomenclature config |
| `nomenclature_fields` | Fields for printing masters |
| `issue_types` | Unload / quality issue reasons |

## CompanyScope (verified)

Models that register `CompanyScope` in `booted()`:

`Brand`, `Line`, `Part`, `PartCategory`, `Stage`, `PrintingCategory`, `PrintingMaster`, `ProductionModel`, `ModelStage`, `ModelStagePart`, `ProductionPlanning`.

**Not CompanyScoped:** `WipLabel` (archive soft-delete scope), `CustomerLabel` (archive soft-delete scope), and most journey tables — filter via FKs / explicit columns in queries.

## Production model graph

```
production_models
    └── model_stages (stage_sequence, is_wip_stage, is_final_stage,
                      scan_type, mqtt_validation_type, allow_manual_unload, btw_*)
            ├── model_stage_parts
            ├── model_stage_scan_types
            ├── model_stage_print_configs
            └── stage_validation_rules
```

`ProductionModel` fillable includes (among others): brand, material/ERP codes, `wip_prefix`, OQC/ELT Excel cell columns, `customer_serial_generation_type`, clone metadata.

`ModelStage` scan type constants: `no_scan`, `wip_scan`, `previous_stage_label`.  
MQTT validation type constants: `manual`, `automatic`.

## Planning

| Table | Notes |
|-------|-------|
| `production_plannings` | qty, line_id (nullable per migration), model, status, pallet_size, smog_hours_duration, starting_sequence. Migrations add `is_sap_planning`, `sap_production_order_id`. **`ProductionPlanning::$fillable` does not currently include SAP columns.** |
| `production_planning_stages` | Per model_stage activation |
| `production_planning_trace_maps` | Snapshot used at runtime; has `active_trace_maps` global scope on the model |

### Planning header status (`ProductionPlanning::statuslist`)

| Value | Name |
|-------|------|
| 0 | In-active |
| 1 | Active |
| 2 | Completed |
| 3 | Paused |

`change-status` validation accepts `0,1,2,3,4` (`ProductionPlanningController`). Status `4` is commented as Stop in a controller comment and is **not** in `statuslist()` — treat `4` as accepted by validation but **display name unverified** beyond controller comments.

### Planning stage status (`ProductionPlanningStage::statuslist` + migration comment)

| Value | Name |
|-------|------|
| 0 | In-active |
| 1 | Active |
| 2 | Completed |
| 3 | Paused |

Frontend `PRODUCTION_PLANNING_STAGE_STATUS` in `apiInstances.js` matches these values.

## WIP journey

```
wip_labels
    ├── wip_label_stage_histories
    ├── wip_label_stage_checks
    │       └── wip_label_stage_check_attempts
    ├── wip_label_scan_logs
    └── wip_label_unloads
```

### `wip_labels`

- Soft delete + archived `deleted_wip_code` (archive scope)
- Global unique `wip_code` (migration-enforced)
- Flags include `is_printed`, `is_unloaded`, `print_count`

### `wip_label_stage_checks.check_type` (values observed in code)

| check_type | Where used |
|------------|------------|
| `wip_generate` | WIP creation at WIP stage |
| `wip_scan` | WIP barcode scan |
| `previous_label_scan` | Prior-label scan (`CHECK_TYPE_PREVIOUS_LABEL_SCAN`) |
| `part` | Part scan checks |
| `print` | Print station checks (can link `customer_labels`) |
| `mqtt` | MQTT parameter checks |
| `rule` | Written in `ProductionPlanningTraceMapService` expected-check definitions |
| `wip_label` | Appears in some `StationValidationController` payloads/logging paths |

Do not invent other check_type strings without confirming writers/readers.

### Check status (`WipLabelStageCheck` constants)

| Value | Constant | Completion |
|-------|----------|------------|
| 0 | `STATUS_PENDING` | |
| 1 | `STATUS_IN_PROGRESS` | |
| 2 | `STATUS_PASSED` | Pass-equivalent |
| 3 | `STATUS_FAILED` | |
| 4 | `STATUS_BYPASS` | Pass-equivalent (`isPassEquivalent`) |

## Customer labels & quality

| Table | Purpose |
|-------|---------|
| `customer_labels` | Serials; block/unblock columns (migrations) |
| `customer_label_excel_uploads` / `customer_label_excel_serials` | Preloaded serials for `excel_upload` |
| `customer_label_qualities` | OQC/ELT/Smog status fields |
| `customer_label_quality_uploads` | Quality Excel upload records |

## MQTT / machines

| Table | Purpose |
|-------|---------|
| `external_machine_data` | Source for **automatic** MQTT validation |

## Dispatch

| Table | Purpose |
|-------|---------|
| `dispatch_sales_orders` | Includes `is_sap_order` (boolean cast on model) |
| `dispatch_sales_order_items` | Scanned labels on an order |

## Eloquent models present (API domain)

Under `app/Models/`: Company, User, Role, UserLineMapping, Menu, UserMenuPermission, Line, Brand, Part, PartCategory, Stage, PrintingCategory, PrintingMaster, NomenclatureField, IssueType, ProductionModel, ModelStage, ModelStagePart, ModelStageScanType, ModelStagePrintConfig, StageValidationRule, ProductionPlanning, ProductionPlanningStage, ProductionPlanningTraceMap, WipLabel, WipLabelStageHistory, WipLabelStageCheck, WipLabelStageCheckAttempt, WipLabelScanLog, WipLabelUnload, CustomerLabel, CustomerLabelExcelUpload, CustomerLabelExcelSerial, CustomerLabelQuality, CustomerLabelQualityUpload, ExternalMachineData, DispatchSalesOrder, DispatchSalesOrderItem.

## Conventions for AI

1. Prefer (`production_planning_id`, `model_stage_id`, `stage_id`) together for station context.
2. Prefer **trace maps** for active-planning runtime config.
3. SAP DB columns may exist while model `$fillable` omits them — do not assume mass-assignment of SAP fields works without code changes.
4. Soft-deleted WIP codes use archive strategy — follow existing patterns.

## Gaps / not fully documented here

- Full column lists and every index (see migrations).
- Exact personal_access_tokens / jobs / cache / sessions Laravel tables (framework defaults).
- Whether every journey table always has `company_id` populated — verify per migration before relying on it.
