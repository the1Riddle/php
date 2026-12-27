<?php

return [
    'channel' => 'logmachine',
    'level' => \Monolog\Level::Debug,
    'log_file' => __DIR__ . '/../logs/logmachine.log',
    'error_file' => __DIR__ . '/../logs/logmachine-error.log',
    'transport_error_file' => __DIR__ . '/../logs/transport-error.log',

    'local' => [
        'color' => true,
        'emoji' => true,
    ],

    'central' => [
        'url' => 'https://logmachine.org',
        'default_format' => true, // Console layout only
        'http_enabled' => false,
        'websocket_enabled' => false,
        'socketio_path' => 'api/socket.io',
        'health_endpoint' => '/health', // Override for your server
        'room' => '', // Defaults to lowercase user_module
        // 'user' => 'alice',
        // 'module' => 'checkout',
        'auth' => null, // Prefer LM_AUTH_TOKEN with write access to this room
        'headers' => [],
        'timeout' => 30,
        'connect_timeout' => 10,
        'verify_ssl' => true,
        'user_agent' => 'LogMachine-PHP/1.0',
        'reconnect_delay' => 1,
    ],

    'http_retries' => 2,
    'http_retry_delay' => 1,
];
