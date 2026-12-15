<!--
============================================================
Author : Kiran-Designx
Date : 2026-07-20
Description : AI entrypoint for TraceMaster backend — stack,
              domain map, and pointers to sibling docs.
============================================================
-->

# TraceMaster Backend — CLAUDE.md

AI assistants should read this file first, then the sibling docs in `docs/ai/` as needed.

**Last verified against codebase:** 2026-07-20.

## What this system is

**TraceMaster** backend (`trace-master-admin`) is a Laravel 11 JSON API for manufacturing-line traceability. From `routes/api.php` and related controllers it supports:

- Masters: users, lines, parts, part categories, brands, stages, printing categories/masters, issue types, menus
- Production models (stages, parts, scan types, print configs, validation rules) and production plannings
- WIP generate/scan, prior-label scan, part scan, MQTT validate/print, SSE station updates
- Quality (OQC/ELT Excel, Smog 6h/12h, block/unblock customer serials)
- Reports (daily production, repair/rework, serial no), dashboard KPI, dispatch sales orders
- Customer-label Excel serial upload for `excel_upload` models

SAP client/controller code exists under `app/Services/Sap*` and `app/Http/Controllers/Api/sap_integration/` but **no SAP routes are registered in `routes/api.php`**. See [SAP_INTEGRATION.md](./SAP_INTEGRATION.md).

## Tech stack (from `composer.json`)

| Layer | Choice |
|-------|--------|
| Runtime | PHP `^8.2` |
| Framework | Laravel `^11.31` |
| Auth | Laravel Sanctum `^4.3` |
| MQTT | `php-mqtt/client` `^2.3` |
| Excel | `phpoffice/phpspreadsheet` `^5.7` |
| DB | Default connection `mysql` (`config/database.php` → `env('DB_CONNECTION', 'mysql')`). Actual host/DB name come from `.env` (not documented here). |

## Repo map

```
app/
  Http/Controllers/Api/     # HTTP layer (incl. empty MqttWipStationController stub)
  Services/                 # Domain logic
  Models/                   # Eloquent
  Helpers/ApiResponse.php   # JSON envelope
  Middleware/               # LogHttpRequest, CheckUserActive, Admin, CanDelete
  Scopes/CompanyScope.php   # company_id filter (not on all models — see DATABASE.md)
config/
  mqtt.php
  role_permissions.php
  printing.php
  sap.php                   # Referenced by Sap* services; SAP unused in product flow
routes/api.php              # /api/v1 routes (source of truth for HTTP API)
database/migrations/
docs/ai/
```

No custom Artisan command classes under `app/Console/` were found; `routes/console.php` only registers the default `inspire` command.

## Domain vocabulary

| Term | Meaning in this codebase |
|------|--------------------------|
| Company | Tenant (`companies`); users have `company_id` |
| Line | `lines` row; `line_code` used in MQTT print/validate topics |
| Stage | Catalog row in `stages`; `stage_code` used in MQTT topics |
| Production model | `production_models` + ordered `model_stages` |
| Model stage | `model_stages` (sequence, WIP/final flags, scan/MQTT/print config) |
| Production planning | `production_plannings` run of a model (optionally on a line) |
| Trace map | `production_planning_trace_maps` — planning-scoped stage snapshot |
| WIP label | `wip_labels.wip_code` unit tracked through the journey |
| Stage check | `wip_label_stage_checks` checklist row |
| Customer label | `customer_labels` (print/serials; quality/dispatch) |
| Station | UI/API context for one planning + model stage (not a dedicated table) |

## Roles (`App\Helpers\RolePermission`)

| `role_id` | Constant | Notes |
|-----------|----------|-------|
| 1 | `SUPER_ADMIN_ROLE_ID` | Allowed by `AdminMiddleware`; default delete role |
| 2 | `ADMIN_ROLE_ID` | Allowed by `AdminMiddleware` |
| 3 | `USER_ROLE_ID` | Operator; menu keys via `allowed_menus` on frontend |

`AdminMiddleware`: role `1` always passes; otherwise requires role `2` or returns 403 `"Only admin can perform this action"`.

## Documentation index

| Doc | Contents |
|-----|----------|
| [ARCHITECTURE.md](./ARCHITECTURE.md) | Layers, middleware, flows |
| [DATABASE.md](./DATABASE.md) | Tables, statuses, CompanyScope list |
| [API_GUIDELINES.md](./API_GUIDELINES.md) | Envelope, auth, route groups, SSE events |
| [MQTT_FLOW.md](./MQTT_FLOW.md) | Topics, manual/automatic validate, print |
| [SAP_INTEGRATION.md](./SAP_INTEGRATION.md) | Dormant SAP code — **not routed** |
| [BUSINESS_RULES.md](./BUSINESS_RULES.md) | Journey, scans, quality, unload |

## Working conventions for AI changes

1. Prefer **Services** for business logic; keep controllers thin.
2. Return `App\Helpers\ApiResponse` (`status` / `message` / `data` or `errors`).
3. Respect `CompanyScope` where applied; do not assume every table is company-scoped.
4. Add file-change comments per project rule (`Kiran-Designx | YYYY-MM-DD`).
5. Planning-scan / MQTT / SSE paths are hot — avoid N+1; keep print MQTT after DB commit.
6. Do not wire SAP into live flows unless explicitly requested.

## Related frontend

Companion UI repo: `tracemaster` → `docs/ai/`.
