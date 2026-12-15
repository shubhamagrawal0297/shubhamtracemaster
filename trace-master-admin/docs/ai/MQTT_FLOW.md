<!--
============================================================
Author : Kiran-Designx
Date : 2026-07-20
Description : MQTT publish/subscribe, print jobs, and stage
              validation flows for TraceMaster.
============================================================
-->

# MQTT Flow

**Last verified against codebase:** 2026-07-20.

Core: `MqttStageChecksService`, `MqttValidationController`, `StationValidationController::mqttPrint`, `WipGenerateController::mqttGenerate`.  
Config: `config/mqtt.php` (`MQTT_*` env).

When `config('mqtt.enabled')` is false, broker operations return skipped/disabled-style results (see service helpers) rather than connecting.

## Concepts

| Concept | Implementation |
|---------|----------------|
| Topic prefix | `config('mqtt.topic_prefix')` default `trace` |
| Manual MQTT validation | `ModelStage::MQTT_VALIDATION_TYPE_MANUAL` — broker publish/subscribe via `fetchReadingsFromBroker` |
| Automatic MQTT validation | `ModelStage::MQTT_VALIDATION_TYPE_AUTOMATIC` — read `external_machine_data` inside `sendMqttRules` path |
| Print topic | `MqttStageChecksService::printMqttTopic` → `{prefix}/print/{line_code}/{stage_code}` |
| Validate topic helper | `validateMqttTopic` → `{prefix}/validate/{line_code}/{stage_code}` |
| Subscribe template | `config('mqtt.topic_template')` default `{prefix}/{production_planning_id}/{model_stage_id}/{parameter_key}` |
| Publish template | `config('mqtt.publish_topic_template')` default `{prefix}/{stage}/{wiplabel_id}/{production_planning_id}` (used when `publish_enabled`) |

`line_code` / `stage_code` for print/validate helpers are normalized (forbidden MQTT chars replaced) and expected from **trace map** context in call sites.

## Endpoints (`routes/api.php`)

| Method | Path | Auth | Handler |
|--------|------|------|---------|
| POST | `/planning-scan/send-mqtt-rules` | none | `MqttValidationController::sendMqttRules` |
| POST | `/planning-scan/mqtt-validation` | none | `MqttValidationController::mqttValidation` |
| POST | `/planning-scan/mqtt-print` | sanctum | `StationValidationController::mqttPrint` |
| POST | `/planning-scan/print-action` | none | `StationValidationController::printAction` |
| POST | `/mqtt-wip-station/generate` | none | `WipGenerateController::mqttGenerate` |

`MqttWipStationController` is an empty stub (handlers moved to `WipGenerateController`).

## Manual validation (high level)

```
POST send-mqtt-rules
  validate planning/stage context + MQTT validation type
  checklist readiness guard
  if automatic → external_machine_data path (no broker)
  if manual → build rules, fetchReadingsFromBroker (publish template + subscribe topic_template)
        │
        ▼
POST mqtt-validation (client/hardware)
  compare readings to rules
  update wip_label_stage_checks (check_type mqtt) + attempts
  may evaluate stage completion
```

Exact operator/tolerance comparison logic lives in `MqttValidationController` — read that file before changing validation math.

## Automatic validation

When `mqtt_validation_type === automatic`, `sendMqttRules` uses `validateMqttFromExternalMachineData`.  
If no matching machine row: error message constant  
`Machine data not found for the scanned WIP and stage. Please ensure the machine has published its data and try again.`

## Print sequence

Comments in `MqttStageChecksService::publishWipLabelPrintJob` require calling **after DB commits** for `wip_labels` + `wip_label_stage_checks`.

```
WIP generate completed / Print / Reprint
  → mqtt-print (or print-action)
  → publishWipLabelPrintJob
       topic: {prefix}/print/{line_code}/{stage_code}
       payload fields include wip_label_id, model_stage_id, CSSNO, DATE,
       production_planning_id, line_code, stage_code, station_id,
       optional production_model_data, cssno_nomenclature_data
```

Related: `MqttPrintNomenclatureService`, `MqttWipPostGeneratePrintService`.

SSE may emit `wip_generate_completed`; frontend scan screen uses that to trigger print in some paths (`ScanStageScreen`).

## Hardware WIP generate

```
POST /mqtt-wip-station/generate
  body includes company_id, line_code, stage_code, optional production_planning_id
  → WipGenerateController::mqttGenerate
```

UI non-MQTT generate: `POST /planning-scan/wip-generate` (`auth:sanctum`).

## SSE events relevant to MQTT/WIP

Backend can emit (among others): `wip_label_generated`, `wip_generate_completed`, `station_checks_updated`, `stage_completed`, `change`, `reconnect`.  
Frontend hook listens to a subset (see frontend `API_CONSUMPTION.md`) — **`stage_completed` is not listened to by `usePlanningSSE`**.

## Failure modes (verified patterns)

| Situation | Behavior |
|-----------|----------|
| MQTT disabled | Skipped/disabled response structures from service |
| Missing line/stage codes for print | Error / skip — empty topic |
| Non-MQTT stage on send-mqtt-rules | 422 with message that stage validation type must be MQTT |
| Checklist not ready | Guard response from readiness service |
| Automatic mode, no `external_machine_data` | Error with machine-data-not-found message |

## AI change tips

1. Keep print publishes after DB commit.
2. Use trace-map `line_code` / `stage_code` for print/validate topics.
3. Preserve manual vs automatic branching in `MqttValidationController`.
4. Prefer `WipLabelStageCheckAttemptService` when recording attempts.
5. Re-read `config/mqtt.php` before changing topic shapes.
