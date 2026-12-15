<?php

return [

    'enabled' => (bool) env('MQTT_ENABLED', true),

    'host' => env('MQTT_HOST', '127.0.0.1'),

    'port' => (int) env('MQTT_PORT', 1883),

    'username' => env('MQTT_USERNAME'),

    'password' => env('MQTT_PASSWORD'),

    'client_id_prefix' => env('MQTT_CLIENT_ID_PREFIX', 'trace-master'),

    'use_tls' => (bool) env('MQTT_TLS', false),

    'protocol' => env('MQTT_PROTOCOL', '3.1.1'),

    'subscribe_timeout' => (float) env('MQTT_SUBSCRIBE_TIMEOUT', 8.0),

    'connect_timeout' => (int) env('MQTT_CONNECT_TIMEOUT', 10),

    'keep_alive_interval' => (int) env('MQTT_KEEP_ALIVE', 30),

    /**
     * Placeholders: {prefix}, {production_planning_id}, {model_stage_id}, {parameter_key}, {rule_id}, {wip_code}
     * Use {wip_code} only if the client sends wip_code; empty string is substituted when absent.
     */
    'topic_template' => env(
        'MQTT_TOPIC_TEMPLATE',
        '{prefix}/{production_planning_id}/{model_stage_id}/{parameter_key}'
    ),

    'topic_prefix' => env('MQTT_TOPIC_PREFIX', 'trace'),

    /*
    |--------------------------------------------------------------------------
    | Publish topic + payload
    |--------------------------------------------------------------------------
    |
    | Default topic format:
    |   {prefix}/{stage}/{wiplabel_id}/{production_planning_id}
    |
    | Example:
    |   trace/hvir/123/8
    |
    | Payload JSON includes planning/stage/WIP metadata plus actual parameter values.
    |
    */
    'publish_enabled' => filter_var(env('MQTT_PUBLISH_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /** Empty string disables publishing (subscribe-only). */
    'publish_topic_template' => env(
        'MQTT_PUBLISH_TOPIC_TEMPLATE',
        '{prefix}/{stage}/{wiplabel_id}/{production_planning_id}'
    ),

    'publish_qos' => min(2, max(0, (int) env('MQTT_PUBLISH_QOS', 1))),

];
