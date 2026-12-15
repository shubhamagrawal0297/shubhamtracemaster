<!--
============================================================
Author : Kiran-Designx
Date : 2026-07-20
Description : SAP CPI integration notes — code exists but is
              not used in the current TraceMaster product flow.
============================================================
-->

# SAP Integration

**Status: NOT USED in the current product flow.**  
**Last verified against codebase:** 2026-07-20.

## Verified facts

1. **No SAP routes** appear in `routes/api.php` (search for `Sap` / `sap` under `routes/` returns none).
2. Controllers exist:
   - `app/Http/Controllers/Api/sap_integration/SapPartsController.php`
   - `app/Http/Controllers/Api/sap_integration/SapProductionPlanningController.php`
3. Services exist:
   - `SapIntegrationService` (material master → parts upsert; sets `is_sap_part` in write arrays)
   - `SapTokenService`
   - `SapProductionPlanningService`
4. Migrations added SAP-related columns:
   - `parts.is_sap_part`
   - `production_plannings.is_sap_planning`, `sap_production_order_id`
   - `companies` plant code migration
   - `dispatch_sales_orders.is_sap_order`
5. **Model mass-assignment gap:** `Part::$fillable` and `ProductionPlanning::$fillable` do **not** currently list the SAP columns (as of this review). Services that write those columns should be inspected before assuming Eloquent mass assignment works.
6. No SAP Artisan commands were found under `app/Console/`.
7. Frontend has **no** SAP sync UI/docs in active use.

## Config

`SapIntegrationService` / `SapTokenService` call `config('sap.*')` (e.g. `verify_ssl`, `http_timeout`, `material_master_url`, `product_type`, `initial_last_change_datetime`).  
A `config/sap.php` file is indexed in the workspace; if it is missing in a given checkout, those config keys will be unset/null unless provided another way. **Confirm file presence in the working tree before relying on SAP config.**

## What to do when coding today

1. Do not require SAP IDs for planning/parts validity.
2. Do not call Sap* services from planning-scan, quality, MQTT, or dispatch product paths unless the task explicitly enables SAP.
3. Leave SAP columns as dormant metadata.
4. If enabling SAP: register authenticated routes, fix `$fillable`/upsert strategy, document CPI contracts, add UI, update this file.

## Unverified / out of scope here

- Live CPI endpoint contracts and sample payloads (not present as OpenAPI in-repo for SAP).
- Whether any external scheduler outside this repo calls the Sap controllers.
- Production env `SAP_*` values (secrets; not documented).

## Summary

> SAP is unfinished/unwired infrastructure. Prefer local TraceMaster masters and plannings unless explicitly asked to enable SAP.
