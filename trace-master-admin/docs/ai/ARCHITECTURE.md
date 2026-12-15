<!--
============================================================
Author : Kiran-Designx
Date : 2026-07-20
Description : Backend architecture — layers, auth, middleware,
              and core request flows for TraceMaster API.
============================================================
-->

# Architecture

**Last verified against codebase:** 2026-07-20.

## High-level

```
Operator / Admin UI (tracemaster)
        │  HTTPS JSON + SSE
        ▼
Laravel API (routes/api.php → Controllers)
        │
        ├─► Services (domain rules)
        ├─► Eloquent Models (+ CompanyScope on some models)
        ├─► MQTT broker via php-mqtt/client (when MQTT_ENABLED)
        └─► DB (default mysql from config/database.php)
```

## Layering

| Layer | Responsibility | Examples |
|-------|----------------|----------|
| Routes | `/api/v1` groups + middleware | `routes/api.php` |
| Controllers | Validate, call services, `ApiResponse` | `StationValidationController`, `MqttValidationController` |
| Services | Domain rules | `WipLabelJourneyService`, `MqttStageChecksService` |
| Models | Tables, relations, constants | `WipLabel`, `ModelStage`, `WipLabelStageCheck` |
| Middleware | Authz / logging / active-user | see below |
| Helpers | Envelope + role helpers | `ApiResponse`, `RolePermission` |

## Multi-tenancy

- Users have `company_id`.
- Models that call `static::addGlobalScope(new CompanyScope)` auto-filter by the authenticated user's company. **Verified list:** `Brand`, `Line`, `Part`, `PartCategory`, `Stage`, `PrintingCategory`, `PrintingMaster`, `ProductionModel`, `ModelStage`, `ModelStagePart`, `ProductionPlanning`.
- `WipLabel` does **not** use `CompanyScope`; it uses soft-delete archive scopes. Isolation is via planning FKs / explicit `company_id` columns where present — do not assume global company scoping on WIP queries.
- `ProductionPlanningStage` imports `CompanyScope` in the file but **does not** register it in `booted()` (as of this review).

## Authentication & session health

1. `POST /api/v1/login` → Sanctum personal access token (`AuthController`).
2. Most JSON APIs: `auth:sanctum` + `Authorization: Bearer {token}`.
3. `GET /api/v1/auth/ping` (sanctum): used by frontend `AppLayout` heartbeat; `CheckUserActive` can 401 disabled/deleted users.
4. SSE: `SseController` accepts `?token=` and validates with `PersonalAccessToken::findToken` (EventSource cannot send headers).

Unauthenticated API exceptions render `ApiResponse::error('Unauthenticated', 401)` (`bootstrap/app.php`).

## Middleware

Registered in `bootstrap/app.php`:

| Alias / stack | Class | Verified behavior |
|---------------|-------|-------------------|
| `admin` | `AdminMiddleware` | role_id `1` OK; else must be `2` or 403 |
| `can_delete` | `CanDeleteMiddleware` | roles from `config/role_permissions.php` (`delete_role_ids`; default Super Admin only) |
| API append | `LogHttpRequest` | HTTP logging |
| API append | `CheckUserActive` | Blocks disabled/deleted authenticated users |

## Core flows (verified entrypoints)

### 1. Model → planning → scan

```
ProductionModel + ModelStages (+ parts, scan types, print configs, rules)
        → ProductionPlanning + ProductionPlanningStages
        → ProductionPlanningTraceMap (sync via PlanningTraceMapController)
        → WipGenerateController / StationValidationController / MqttValidationController
        → WipLabel + histories + stage checks
        → PlanningStageCompletionService
```

### 2. Operator station (`StationValidationController`)

Under `/planning-scan` (auth group unless noted):

- `wip-scan`, `prior-label-scan`, `part-scan`
- `mqtt-print`, `manual-unload`
- `station-checks`, `context`
- `print-action` — **no** `auth:sanctum` in `routes/api.php`

### 3. MQTT (`MqttValidationController` + `MqttStageChecksService`)

- `send-mqtt-rules` / `mqtt-validation` — **no** `auth:sanctum` in route group
- Manual: broker publish/subscribe; Automatic: `external_machine_data`
- Print: `publishWipLabelPrintJob` → `{prefix}/print/{line_code}/{stage_code}`

### 4. SSE (`SseController`)

Polls every **3s** (`POLL_INTERVAL`); max lifetime **90s** (`MAX_LIFETIME`) then emits `reconnect`.

**Emitted event names (code):** `connected`, `stage_completed`, `wip_generate_completed`, `wip_label_generated`, `station_checks_updated`, `change`, `reconnect`.

### 5. Quality & dispatch

- `QualityController` + `QualityService` / `CustomerLabelBlockService` / Excel upload services
- `DispatchSalesOrderController` + `DispatchSalesOrderService`

## Controllers (API)

| Controller | Role |
|------------|------|
| `AuthController` | Login / logout |
| `UserController` | Users, profile, password, status |
| `MenuPermissionController` | Menus + per-user menu keys (admin) |
| `ConfigController` | Dropdown/config endpoints listed in `routes/api.php` |
| `LineController`, `PartController`, `PartCategoryController`, `StageController`, `BrandController` | Masters |
| `PrintingMasterController`, `PrintingCategoryController` | Printing masters |
| `IssueTypeController` | Issue types |
| `ProductionModelController` | Model CRUD, clone, stage configure, BTW upload |
| `ProductionPlanningController` | Planning CRUD, operator stages, stage status |
| `PlanningTraceMapController` | Trace map get/sync |
| `WipLabelController` | Admin WIP label list/create/delete/mark-printed |
| `WipGenerateController` | `planningGenerate` + `mqttGenerate` |
| `StationValidationController` | Scans, print, unload, station checks |
| `MqttValidationController` | send-mqtt-rules + mqtt-validation |
| `SseController` | SSE stream |
| `PlanningScanBlockingContextController` | Scan blocking context |
| `QualityController` | Quality APIs |
| `CustomerLabelExcelController` | Excel serial upload |
| `LineDailyProductionReportController`, `WipLabelUnloadController`, `SerialNoReportController` | Reports |
| `DispatchSalesOrderController` | Dispatch orders |
| `DashboardController` | KPI + planning vs actual |
| `MqttWipStationController` | **Empty stub** — comment says handlers moved to `WipGenerateController` |
| `ModelStageScanTypeController` | Present as a class file; **not referenced in `routes/api.php`** as of this review |
| `sap_integration\SapPartsController`, `SapProductionPlanningController` | Exist; **not registered in `routes/api.php`** |

## Services (non-exhaustive)

| Service | Role |
|---------|------|
| `WipLabelJourneyService` | Histories, checks, prior-stage incomplete guard |
| `WipLabelStageCheckTypeResolver` | Resolve primary check type (`wip_generate` / `wip_scan` / `previous_label_scan`) |
| `WipLabelStageCheckAttemptService` | Attempt rows |
| `WipLabelChecklistReadinessService` | Checklist readiness guards |
| `WipLabelStationChecksGeneratorService` | Station check materialization |
| `PlanningStageCompletionService` | Stage/planning completion |
| `ProductionPlanningTraceMapService` | Trace map sync/read |
| `StageConfigSyncService` | Stage config sync into expected checks |
| `MqttStageChecksService` | Broker connect, print/validate topics, readings |
| `MqttPrintNomenclatureService` | Print nomenclature / CSSNO data |
| `MqttWipPostGeneratePrintService` | Post-generate print orchestration |
| `QualityService`, `CustomerLabelBlockService`, Excel readers/uploaders | Quality |
| `DispatchSalesOrderService` | Dispatch |
| `DashboardService`, report services | Dashboard / reports |
| `ProductionModelService`, `ProductionModelCloneService` | Models |
| `LastGeneratedLabelSerialService` | Serial helpers for config responses |
| `SapIntegrationService`, `SapTokenService`, `SapProductionPlanningService` | SAP — dormant / unwired |

## Config of note

- `config/mqtt.php` — enable, broker, `topic_template`, `publish_topic_template`, QoS
- `config/role_permissions.php` — `delete_role_ids`
- `config/printing.php` — printing settings
- `config/sap.php` — referenced by Sap* services (SAP unused in routed product flow)

## Design principles evidenced in code

1. Runtime station behavior uses **trace maps** for planning-scoped config.
2. Stage completion uses `wip_label_stage_checks` pass-equivalent statuses (`PASSED` / `BYPASS`).
3. Attempts logged on `wip_label_stage_check_attempts`.
4. Soft deletes on many masters and WIP labels; WIP code archive on soft delete.
5. Admin mutate vs operator read often split across middleware groups in `routes/api.php`.

## Jobs / events / queues

No domain-specific Job/Event classes were found under a dedicated `app/Jobs` or `app/Events` tree during this review. Queue tables exist via Laravel default migrations; product flows reviewed are largely synchronous request/response (+ SSE polling loop).
