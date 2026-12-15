<!--
============================================================
Author : Kiran-Designx
Date : 2026-07-20
Description : API conventions — auth, envelopes, route groups,
              and patterns for TraceMaster backend endpoints.
============================================================
-->

# API Guidelines

**Last verified against codebase:** 2026-07-20.  
**Route source of truth:** `routes/api.php`.

Base path: **`/api/v1`** (Laravel `api` prefix + route group).  
Also: `GET /api/status` (outside `v1`), Laravel health `GET /up`.

## Response envelope (`App\Helpers\ApiResponse`)

**Success**

```json
{
  "status": "success",
  "message": "Success",
  "data": {}
}
```

**Error**

```json
{
  "status": "error",
  "message": "Human-readable reason",
  "errors": {}
}
```

Common HTTP codes in practice: **422** validation, **401** unauthenticated / inactive user, **403** admin/delete forbidden, **404** not found, **500** unexpected (some controllers catch `Exception` and return message).

## Authentication

| Mechanism | Usage |
|-----------|--------|
| Sanctum Bearer | Routes with `auth:sanctum` |
| Query `token` | SSE stream only (`SseController`) |
| No `auth:sanctum` | Listed below |

### Routes without `auth:sanctum` (verified in `routes/api.php`)

Inside a second `planning-scan` group and MQTT station group:

- `POST /planning-scan/print-action`
- `GET /planning-scan/sse/{production_planning_id}` (token query still required by controller)
- `POST /planning-scan/send-mqtt-rules`
- `POST /planning-scan/mqtt-validation`
- `POST /mqtt-wip-station/generate`

Also: `POST /login`, `GET /status`.

All other product routes in `api.php` use `auth:sanctum` (often plus `admin` / `can_delete`).

## Middleware patterns

```
auth:sanctum                 → authenticated user
auth:sanctum + admin         → role_id 1 or 2
… + can_delete               → config/role_permissions.php delete_role_ids
```

## Route groups (summary — see `routes/api.php` for exact verbs)

| Prefix | Auth | Purpose |
|--------|------|---------|
| `/login`, `/auth/ping` | ping: sanctum | Auth |
| `/user/*` | sanctum; menu endpoints also `admin` | Users & profile |
| `/menus` | sanctum + admin | Menu master list |
| `/line`, `/part-category`, `/part`, `/stage`, `/brand`, `/printing-*` | sanctum + admin | Masters |
| `/issue-types` | mixed (read vs admin write) | Issue types |
| `/config/*` | sanctum | Dropdowns (methods on `ConfigController`) |
| `/production-model/*` | sanctum + admin | Models |
| `/production-planning/*` | mixed | Planning |
| `/planning-validation/*` | sanctum + admin | Trace map |
| `/wip-label/*` | sanctum + admin | Admin WIP labels |
| `/planning-scan/*` | mixed | Generate / scan / MQTT / SSE / print |
| `/mqtt-wip-station/generate` | none | Hardware WIP generate → `WipGenerateController::mqttGenerate` |
| `/quality/*` | sanctum | Quality |
| `/reports/*` | sanctum | Reports |
| `/dispatch-sales-orders/*` | mixed | Dispatch |
| `/dashboard/*` | sanctum | KPIs |
| `/customer-label-excel/*` | sanctum | Excel serials |

**Not in `routes/api.php`:** SAP controllers, `ModelStageScanTypeController` routes (class exists unused by router as of review).

## Config endpoints actually routed

From `routes/api.php` → `ConfigController`:  
`stages`, `part-categories`, `parts`, `lines`, `models`, `dependency-types`, `validation-types`, `scan-types`, `production-planning-status`, `production-plannings`, `brands`, `printing-categories`, `planning-stages/{id}`, `nomenclature-fields`, `production-model-configs`.

### Frontend helpers that call paths **not** present in `routes/api.php` (as of this review)

These exist in `tracemaster/src/Redux/apiInstances.js` but have **no matching route** in backend `api.php`:

- `GET /config/model-stage/{id}/available-scan-types`
- `GET /config/printing-types`
- `GET /config/validation-operators`
- `GET /config/material-types`

Treat as **frontend/backend mismatch** until routes are added or helpers removed. Do not document them as live API.

## Pagination

Masters/reports commonly use query params `search`, `limit`, `offset`. Some reports also use `from_date`, `to_date`, `status`. Exact validation is per-controller.

## SSE contract

`GET /api/v1/planning-scan/sse/{production_planning_id}?token=...&model_stage_id=...`

| Event | Emitted by `SseController` |
|-------|----------------------------|
| `connected` | On connect |
| `stage_completed` | When stage completion detected |
| `wip_label_generated` | New WIP |
| `wip_generate_completed` | Generate batch/completion signal |
| `station_checks_updated` | Checks changed |
| `change` | Generic monitored-table change |
| `reconnect` | Max lifetime (90s) |

Frontend `usePlanningSSE` listens for: `change`, `wip_label_generated`, `wip_generate_completed`, `station_checks_updated`, `reconnect` — **it does not register a listener for `stage_completed`** as of this review.

## Adding a new endpoint checklist

1. Add route + middleware in `routes/api.php`.
2. Thin controller + service for non-trivial logic.
3. `ApiResponse` envelope.
4. Respect CompanyScope / company_id where applicable.
5. Add matching helper in frontend `apiInstances.js` only if UI needs it.
6. Change comment `Kiran-Designx | YYYY-MM-DD`.

## Anti-patterns

- Raw Eloquent JSON without envelope
- Business rules only in controllers
- Calling SAP sync from planning/parts product paths (SAP unwired)
- Assuming live `model_stages` alone during an active planning (prefer trace map)
