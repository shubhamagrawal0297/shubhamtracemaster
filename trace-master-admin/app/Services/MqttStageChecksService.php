<?php

namespace App\Services;

use Illuminate\Support\Collection;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\MqttClient;

class MqttStageChecksService
{
    /**
     * Publish a WIP print job to `trace/print/{line_code}/{stage_code}` (codes from trace map snapshot).
     *
     * 2026-04-30: Call only after DB commits for `wip_labels` + `wip_label_stage_checks`
     * (after DB commits: operator SSE `wip_generate_completed` → `planning-scan/mqtt-print`, or
     * `StationValidationController::mqttPrint` for reprint).
     * Payload: wip_label_id, model_stage_id, CSSNO (optional; defaults to wip_code from $fields if omitted),
     * DATE (Y-m-d), production_planning_id, line_code, stage_code, station_id (optional string, empty if absent),
     * production_model_data (optional object from production_models; null if absent),
     * cssno_nomenclature_data (optional object mapping nomenclature column_key -> segment string).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function publishWipLabelPrintJob(array $fields): array
    {
        if (! config('mqtt.enabled')) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => null,
                'skipped' => true,
                'skip_reason' => 'MQTT disabled (MQTT_ENABLED=false).',
            ];
        }

        $lineCode = $this->normalizeMqttPrintTopicSegment((string) ($fields['line_code'] ?? ''));
        $stageCode = $this->normalizeMqttPrintTopicSegment((string) ($fields['stage_code'] ?? ''));
        if ($lineCode === '' || $stageCode === '') {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => 'Missing or invalid line_code or stage_code for MQTT print topic.',
                'skipped' => true,
                'skip_reason' => 'line_code/stage_code required',
            ];
        }

        $wipCode = (string) ($fields['wip_code'] ?? '');
        $cssNo = (string) ($fields['CSSNO'] ?? $wipCode);
        $payloadBody = [
            'wip_label_id' => (string) ($fields['wip_label_id'] ?? ''),
            'model_stage_id' => (string) ($fields['model_stage_id'] ?? ''),
            'CSSNO' => $cssNo,
            'cssno_nomenclature_data' => (object) (is_array($fields['cssno_nomenclature_data'] ?? null)
                ? $fields['cssno_nomenclature_data']
                : []),
            'DATE' => date('Y-m-d'),
            'production_planning_id' => (string) ($fields['production_planning_id'] ?? ''),
            'line_code' => (string) ($fields['line_code'] ?? ''),
            'stage_code' => (string) ($fields['stage_code'] ?? ''),
            'station_id' => (string) ($fields['station_id'] ?? ''),
        ];

        if (array_key_exists('production_model_data', $fields)) {
            $payloadBody['production_model_data'] = $fields['production_model_data'];
        }

        $topic = $this->printMqttTopic($lineCode, $stageCode);

        $host = (string) config('mqtt.host');
        $port = (int) config('mqtt.port');
        $protocol = config('mqtt.protocol') === '3.1.1'
            ? MqttClient::MQTT_3_1_1
            : MqttClient::MQTT_3_1;

        $clientId = sprintf(
            '%s-print-%s',
            rtrim((string) config('mqtt.client_id_prefix'), '-'),
            bin2hex(random_bytes(6))
        );

        $mqtt = null;
        try {
            $mqtt = new MqttClient($host, $port, $clientId, $protocol);

            $settings = (new ConnectionSettings())
                ->setConnectTimeout((int) config('mqtt.connect_timeout'))
                ->setKeepAliveInterval((int) config('mqtt.keep_alive_interval'));

            $username = config('mqtt.username');
            $password = config('mqtt.password');
            if ($username !== null && $username !== '') {
                $settings = $settings->setUsername((string) $username);
            }
            if ($password !== null && $password !== '') {
                $settings = $settings->setPassword((string) $password);
            }

            if (config('mqtt.use_tls')) {
                $settings = $settings->setUseTls(true);
            }

            $mqtt->connect($settings, true);

            $json = json_encode($payloadBody);
            if ($json === false) {
                throw new \RuntimeException('MQTT print payload could not be encoded.');
            }

            $qos = (int) config('mqtt.publish_qos');
            $qosConst = match ($qos) {
                2 => MqttClient::QOS_EXACTLY_ONCE,
                1 => MqttClient::QOS_AT_LEAST_ONCE,
                default => MqttClient::QOS_AT_MOST_ONCE,
            };

            $mqtt->publish($topic, $json, $qosConst, false);

            $publish = [
                'topic' => $topic,
                'qos' => $qos,
                'payload_json' => $json,
                'skipped' => false,
                'skip_reason' => null,
            ];

            return [
                'connected' => true,
                'publish' => $publish,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => null,
                'skipped' => false,
            ];
        } catch (ConnectingToBrokerFailedException $e) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => 'Could not connect to MQTT broker: ' . $e->getMessage(),
                'skipped' => false,
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => $e->getMessage(),
                'skipped' => false,
            ];
        } finally {
            if ($mqtt !== null && $mqtt->isConnected()) {
                try {
                    $mqtt->disconnect();
                } catch (\Throwable) {
                    // ignore disconnect errors
                }
            }
        }
    }

    /**
     * Single MQTT topic segment: trim and replace characters that break topic levels or wildcard rules.
     */
    private function normalizeMqttPrintTopicSegment(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }

        return str_replace(['/', '\\', '+', '#'], '_', $s);
    }

    /**
     * MQTT topic for printing a WIP label & Customer Label.
     */
    public function printMqttTopic(string $lineCode, string $stageCode, ?string $prefix = null): string
    {
        $lineCode = $this->normalizeMqttPrintTopicSegment($lineCode);
        $stageCode = $this->normalizeMqttPrintTopicSegment($stageCode);
        if ($lineCode === '' || $stageCode === '') {
            return '';
        }

        $topicPrefix = trim((string) ($prefix ?? config('mqtt.topic_prefix', 'trace')), '/');
        if ($topicPrefix === '') {
            $topicPrefix = 'trace';
        }

        return $topicPrefix . '/print/' . $lineCode . '/' . $stageCode;
    }

    /**
     * MQTT topic for validating MQTT Rules.
     */
    public function validateMqttTopic(string $lineCode, string $stageCode, ?string $prefix = null): string
    {
        $lineCode = $this->normalizeMqttPrintTopicSegment($lineCode);
        $stageCode = $this->normalizeMqttPrintTopicSegment($stageCode);
        if ($lineCode === '' || $stageCode === '') {
            return '';
        }

        $topicPrefix = trim((string) ($prefix ?? config('mqtt.topic_prefix', 'trace')), '/');
        if ($topicPrefix === '') {
            $topicPrefix = 'trace';
        }

        return $topicPrefix . '/validate/' . $lineCode . '/' . $stageCode;
    }

    /**
     * Publish rules payload to MQTT once (no subscribe/validation read).
     *
     * @param  array<string, mixed>  $publishContext
     * @return array<string, mixed>
     */
    public function publishRulesOnly(array $publishContext = []): array
    {
        if (! config('mqtt.enabled')) {
            return $this->disabledResponse([], []);
        }

        $host = (string) config('mqtt.host');
        $port = (int) config('mqtt.port');
        $protocol = config('mqtt.protocol') === '3.1.1'
            ? MqttClient::MQTT_3_1_1
            : MqttClient::MQTT_3_1;

        $clientId = sprintf(
            '%s-%s',
            rtrim((string) config('mqtt.client_id_prefix'), '-'),
            bin2hex(random_bytes(6))
        );

        $mqtt = null;
        try {
            $mqtt = new MqttClient($host, $port, $clientId, $protocol);

            $settings = (new ConnectionSettings())
                ->setConnectTimeout((int) config('mqtt.connect_timeout'))
                ->setKeepAliveInterval((int) config('mqtt.keep_alive_interval'));

            $username = config('mqtt.username');
            $password = config('mqtt.password');
            if ($username !== null && $username !== '') {
                $settings = $settings->setUsername((string) $username);
            }
            if ($password !== null && $password !== '') {
                $settings = $settings->setPassword((string) $password);
            }

            if (config('mqtt.use_tls')) {
                $settings = $settings->setUseTls(true);
            }

            $mqtt->connect($settings, true);
            $publish = $this->publishStageCheckMessage($mqtt, '', $publishContext);

            return [
                'connected' => true,
                'publish' => $publish,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => null,
            ];
        } catch (ConnectingToBrokerFailedException $e) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => 'Could not connect to MQTT broker: ' . $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => $e->getMessage(),
            ];
        } finally {
            if ($mqtt !== null && $mqtt->isConnected()) {
                try {
                    $mqtt->disconnect();
                } catch (\Throwable) {
                    // ignore disconnect errors
                }
            }
        }
    }

    /**
     * Connect to the broker, optionally publish a JSON message, then optionally
     * subscribe to rule topics and collect payloads.
     *
     * @param  array<string, mixed>  $publishContext
     * @return array<string, mixed>
     */
    public function fetchReadingsFromBroker(
        int $productionPlanningId,
        int $modelStageId,
        ?string $wipCode,
        Collection $traceMaps,
        array $publishContext = []
    ): array {
        if (! config('mqtt.enabled')) {
            return $this->disabledResponse([], []);
        }

        $topicsMeta = $this->collectTopicSubscriptions(
            $productionPlanningId,
            $modelStageId,
            $wipCode,
            $traceMaps
        );

        $publishTemplate = trim((string) config('mqtt.publish_topic_template'));
        $willPublish = (bool) config('mqtt.publish_enabled')
            && $publishTemplate !== '';

        $willSubscribe = $topicsMeta !== [];

        if (! $willPublish && ! $willSubscribe) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => [],
                'error' => 'MQTT is not configured: set MQTT_PUBLISH_TOPIC_TEMPLATE and/or add validation rules for subscribe topics.',
            ];
        }

        $host = (string) config('mqtt.host');
        $port = (int) config('mqtt.port');
        $protocol = config('mqtt.protocol') === '3.1.1'
            ? MqttClient::MQTT_3_1_1
            : MqttClient::MQTT_3_1;

        $clientId = sprintf(
            '%s-%s',
            rtrim((string) config('mqtt.client_id_prefix'), '-'),
            bin2hex(random_bytes(6))
        );

        $mqtt = null;
        $topicsList = array_keys($topicsMeta);

        try {
            $mqtt = new MqttClient($host, $port, $clientId, $protocol);

            $settings = (new ConnectionSettings())
                ->setConnectTimeout((int) config('mqtt.connect_timeout'))
                ->setKeepAliveInterval((int) config('mqtt.keep_alive_interval'));

            $username = config('mqtt.username');
            $password = config('mqtt.password');
            if ($username !== null && $username !== '') {
                $settings = $settings->setUsername((string) $username);
            }
            if ($password !== null && $password !== '') {
                $settings = $settings->setPassword((string) $password);
            }

            if (config('mqtt.use_tls')) {
                $settings = $settings->setUseTls(true);
            }

            $mqtt->connect($settings, true);

            $publishResult = null;
            if ($willPublish) {
                $publishResult = $this->publishStageCheckMessage($mqtt, $publishTemplate, $publishContext);
            }

            $received = [];
            $pendingCount = count($topicsList);

            foreach ($topicsMeta as $topic => $_meta) {
                $mqtt->subscribe($topic, function (
                    string $topic,
                    string $message,
                    bool $retained,
                    array $_matchedWildcards
                ) use (&$received, &$pendingCount, $mqtt): void {
                    if (! isset($received[$topic])) {
                        $received[$topic] = [
                            'payload_raw' => $message,
                            'retained' => $retained,
                        ];
                        $pendingCount--;

                        if ($pendingCount <= 0) {
                            $mqtt->interrupt();
                        }
                    }
                }, MqttClient::QOS_AT_MOST_ONCE);
            }

            if ($willSubscribe && $pendingCount > 0) {
                $deadline = microtime(true) + (float) config('mqtt.subscribe_timeout');
                $loopStartedAt = microtime(true);

                while (microtime(true) < $deadline && $pendingCount > 0 && $mqtt->isConnected()) {
                    $mqtt->loopOnce($loopStartedAt, true);
                }
            }

            $readings = [];
            foreach ($topicsMeta as $topic => $meta) {
                $recv = $received[$topic] ?? null;
                $payloadRaw = $recv['payload_raw'] ?? null;

                $readings[] = [
                    'topic' => $topic,
                    'parameter_key' => $meta['parameter_key'],
                    'rule_id' => $meta['rule_id'],
                    'trace_map_id' => $meta['trace_map_id'],
                    'retained' => $recv['retained'] ?? null,
                    'payload_raw' => $payloadRaw,
                    'value' => $this->decodePayload($payloadRaw),
                    'received' => $recv !== null,
                ];
            }

            return [
                'connected' => true,
                'publish' => $publishResult,
                'readings' => $readings,
                'topics_subscribed' => $topicsList,
                'error' => null,
            ];
        } catch (ConnectingToBrokerFailedException $e) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => $topicsList,
                'error' => 'Could not connect to MQTT broker: ' . $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'publish' => null,
                'readings' => [],
                'topics_subscribed' => $topicsList,
                'error' => $e->getMessage(),
            ];
        } finally {
            if ($mqtt !== null && $mqtt->isConnected()) {
                try {
                    $mqtt->disconnect();
                } catch (\Throwable) {
                    // ignore disconnect errors
                }
            }
        }
    }

    /**
     * Publish payload at configured QoS.
     *
     * @param  array<string, mixed>  $context
     * @return array{topic: string, qos: int, payload_json: string, skipped: bool, skip_reason?: string|null}
     */
    private function publishStageCheckMessage(MqttClient $mqtt, string $publishTemplate, array $context): array
    {
        $prefix = (string) ($context['prefix'] ?? config('mqtt.topic_prefix', 'trace'));
        $stageName = strtolower(trim((string) ($context['stage_name'] ?? $context['stage'] ?? '')));
        $lineStageTopic = trim((string) ($context['mqtt_publish_topic_mode'] ?? '')) === 'line_stage';

        if ($lineStageTopic) {
            $lineCode = trim((string) ($context['line_code'] ?? ''));
            $stageCode = trim((string) ($context['stage_code'] ?? ''));
            $topic = $this->validateMqttTopic($lineCode, $stageCode, $prefix);
            if ($topic === '') {
                return [
                    'topic' => '',
                    'qos' => (int) config('mqtt.publish_qos'),
                    'payload_json' => '',
                    'skipped' => true,
                    'skip_reason' => 'Missing required publish context (line_code / stage_code).',
                ];
            }
            $lineCode = $this->normalizeMqttPrintTopicSegment($lineCode);
            $stageCode = $this->normalizeMqttPrintTopicSegment($stageCode);
        } else {
            $lineCode = trim((string) ($context['line_code'] ?? ''));
            $stageCode = trim((string) ($context['stage_code'] ?? ''));

            if ($stageName === '' || $lineCode === '' || $stageCode === '') {
                return [
                    'topic' => '',
                    'qos' => (int) config('mqtt.publish_qos'),
                    'payload_json' => '',
                    'skipped' => true,
                    'skip_reason' => 'Missing required publish context (stage_name / line_code / stage_code).',
                ];
            }

            if ($stageName === 'print') {
                $topic = $this->printMqttTopic($lineCode, $stageCode, $prefix);
            } elseif ($stageName === 'validate') {
                $topic = $this->validateMqttTopic($lineCode, $stageCode, $prefix);
            } else {
                $topic = sprintf('%s/%s/%s/%s', $prefix, $stageName, $lineCode, $stageCode);
            }
        }

        $actualValues = [];
        $payloadValues = $context['payload_values'] ?? [];
        if (is_array($payloadValues)) {
            $actualValues = $payloadValues;
        } elseif (! empty($context['parameter_key'])) {
            $actualValues = [
                (string) $context['parameter_key'] => $context['actual_value'] ?? null,
            ];
        }

        $payloadLineCode = trim((string) ($context['line_code'] ?? ''));
        $payloadStageCode = trim((string) ($context['stage_code'] ?? ''));

        $payloadBody = [
            'id' => $context['id'] ?? $context['production_planning_id'] ?? null,
            'production_planning_id' => $context['production_planning_id'] ?? null,
            'model_stage_id' => $context['model_stage_id'] ?? null,
            'wip_label_id' => $context['wip_label_id'] ?? null,
            'wip_code' => $context['wip_code'] ?? null,
            'stage' => $lineStageTopic
                ? strtolower(trim((string) ($context['stage'] ?? $context['stage_name'] ?? 'validate')))
                : $stageName,
            'line_code' => $payloadLineCode !== '' ? $payloadLineCode : $lineCode,
            'stage_code' => $payloadStageCode !== '' ? $payloadStageCode : $stageCode,
            'actual_values' => $actualValues,
            'rules' => is_array($context['rules'] ?? null) ? $context['rules'] : [],
        ];
        if (array_key_exists('production_model_data', $context)) {
            $payloadBody['production_model_data'] = $context['production_model_data'];
        }

        $json = json_encode($payloadBody);
        if ($json === false) {
            throw new \RuntimeException('MQTT publish payload could not be encoded.');
        }

        $qos = (int) config('mqtt.publish_qos');
        $qosConst = match ($qos) {
            2 => MqttClient::QOS_EXACTLY_ONCE,
            1 => MqttClient::QOS_AT_LEAST_ONCE,
            default => MqttClient::QOS_AT_MOST_ONCE,
        };

        $mqtt->publish($topic, $json, $qosConst, false);

        return [
            'topic' => $topic,
            'qos' => $qos,
            'payload_json' => $json,
            'skipped' => false,
            'skip_reason' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function disabledResponse(array $readings, array $topicsList): array
    {
        return [
            'connected' => false,
            'publish' => null,
            'readings' => $readings,
            'topics_subscribed' => $topicsList,
            'error' => 'MQTT is disabled (MQTT_ENABLED=false).',
        ];
    }

    /**
     * @return array<string, array{parameter_key: string|null, rule_id: int|null, trace_map_id: int}>
     */
    private function collectTopicSubscriptions(
        int $productionPlanningId,
        int $modelStageId,
        ?string $wipCode,
        Collection $traceMaps
    ): array {
        $template = (string) config('mqtt.topic_template');
        $prefix = (string) config('mqtt.topic_prefix');

        $subs = [];

        foreach ($traceMaps as $traceMap) {
            if (($traceMap->check_type ?? '') !== 'rule') {
                continue;
            }

            $decoded = $traceMap->rules_json;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $rules = is_array($decoded) ? ($decoded['rules'] ?? []) : [];

            foreach ($rules as $rule) {
                if (! is_array($rule)) {
                    continue;
                }

                $parameterKey = isset($rule['parameter_key']) ? (string) $rule['parameter_key'] : null;
                if ($parameterKey === null || $parameterKey === '') {
                    continue;
                }

                $topic = $this->renderTopicTemplate($template, [
                    'prefix' => $prefix,
                    'production_planning_id' => (string) $productionPlanningId,
                    'model_stage_id' => (string) $modelStageId,
                    'parameter_key' => $parameterKey,
                    'rule_id' => isset($rule['id']) ? (string) $rule['id'] : '',
                    'wip_code' => $wipCode ?? '',
                ]);

                $subs[$topic] = [
                    'parameter_key' => $parameterKey,
                    'rule_id' => isset($rule['id']) ? (int) $rule['id'] : null,
                    'trace_map_id' => (int) $traceMap->id,
                ];
            }
        }

        return $subs;
    }

    /**
     * @param  array<string, string>  $vars
     */
    private function renderTopicTemplate(string $template, array $vars): string
    {
        $out = $template;
        foreach ($vars as $key => $value) {
            $out = str_replace('{' . $key . '}', $value, $out);
        }

        return $out;
    }

    private function decodePayload(?string $payloadRaw): mixed
    {
        if ($payloadRaw === null) {
            return null;
        }

        $trimmed = trim($payloadRaw);
        if ($trimmed === '') {
            return '';
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        return $trimmed;
    }
}
