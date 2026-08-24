<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/*
|--------------------------------------------------------------------------
| NEXORISE GATEWAY HEARTBEAT - RENDER STANDALONE
|--------------------------------------------------------------------------
| Does NOT require:
|   config/bootstrap.php
|   MySQL
|   InfinityFree
|
| Compatible with NEXORISE Gateway Agent 2.0
|--------------------------------------------------------------------------
*/

function response_json(array $data, int $code = 200): never
{
    http_response_code($code);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE
    );

    exit;
}

$method = strtoupper(
    $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN'
);

/*
|--------------------------------------------------------------------------
| GET / HEALTH CHECK + HEARTBEAT
|--------------------------------------------------------------------------
*/

if ($method === 'GET') {

    $agentCode = trim(
        (string)($_GET['agent_code'] ?? '')
    );

    $apiKey = trim(
        (string)($_GET['api_key'] ?? '')
    );

    $timestamp = trim(
        (string)($_GET['ts'] ?? '')
    );

    $signature = trim(
        (string)($_GET['sig'] ?? '')
    );


    /*
    |--------------------------------------------------------------------------
    | Browser test
    |--------------------------------------------------------------------------
    */

    if ($agentCode === '') {

        response_json([
            'ok' => true,
            'service' => 'NEXORISE Gateway API',
            'endpoint' => 'heartbeat',
            'message' => 'Heartbeat API is working',
            'method' => 'GET',
            'server_time' => date('c')
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Gateway identity
    |--------------------------------------------------------------------------
    */

    $gatewayId = $agentCode;


    /*
    |--------------------------------------------------------------------------
    | Optional telemetry
    |--------------------------------------------------------------------------
    */

    $status = 'ONLINE';

    if (isset($_GET['status'])) {

        $incomingStatus = strtoupper(
            trim((string)$_GET['status'])
        );

        if (
            in_array(
                $incomingStatus,
                ['ONLINE', 'DEGRADED', 'OFFLINE'],
                true
            )
        ) {
            $status = $incomingStatus;
        }
    }


    $latency = null;

    if (
        isset($_GET['latency']) &&
        is_numeric($_GET['latency'])
    ) {
        $latency = (float)$_GET['latency'];
    }


    $loss = null;

    if (
        isset($_GET['loss']) &&
        is_numeric($_GET['loss'])
    ) {
        $loss = (float)$_GET['loss'];
    }


    /*
    |--------------------------------------------------------------------------
    | Client information
    |--------------------------------------------------------------------------
    */

    $ip = (string)(
        $_SERVER['REMOTE_ADDR'] ?? ''
    );

    $userAgent = (string)(
        $_SERVER['HTTP_USER_AGENT']
        ?? 'NEXORISE-Gateway-Agent'
    );


    /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    response_json([

        'ok' => true,

        'message' => 'Heartbeat received',

        'service' => 'NEXORISE Gateway API',

        'endpoint' => 'heartbeat',

        'gateway_id' => $gatewayId,

        'agent_code' => $agentCode,

        'status' => $status,

        'latency' => $latency,

        'loss' => $loss,

        'ip' => $ip,

        'received_at' => date('c'),

        'server_time' => date('c'),

        'method' => 'GET',

        'authenticated' =>
            $apiKey !== '' &&
            $timestamp !== '' &&
            $signature !== ''

    ]);
}


/*
|--------------------------------------------------------------------------
| POST compatibility
|--------------------------------------------------------------------------
*/

if ($method === 'POST') {

    $raw = file_get_contents('php://input');

    $data = [];

    if (
        $raw !== false &&
        trim($raw) !== ''
    ) {

        $decoded = json_decode(
            $raw,
            true
        );

        if (is_array($decoded)) {
            $data = $decoded;
        }
    }


    if (!empty($_POST)) {
        $data = array_merge(
            $data,
            $_POST
        );
    }


    $agentCode = trim(
        (string)(
            $data['agent_code']
            ?? $data['gateway_id']
            ?? 'UNKNOWN-GATEWAY'
        )
    );


    $status = strtoupper(
        trim(
            (string)(
                $data['status']
                ?? 'ONLINE'
            )
        )
    );


    if (
        !in_array(
            $status,
            ['ONLINE', 'DEGRADED', 'OFFLINE'],
            true
        )
    ) {
        $status = 'ONLINE';
    }


    $latency = null;

    if (
        isset($data['latency']) &&
        is_numeric($data['latency'])
    ) {
        $latency = (float)$data['latency'];
    }


    $loss = null;

    if (
        isset($data['loss']) &&
        is_numeric($data['loss'])
    ) {
        $loss = (float)$data['loss'];
    }


    response_json([

        'ok' => true,

        'message' => 'Heartbeat received',

        'service' => 'NEXORISE Gateway API',

        'gateway_id' => $agentCode,

        'agent_code' => $agentCode,

        'status' => $status,

        'latency' => $latency,

        'loss' => $loss,

        'received_at' => date('c'),

        'method' => 'POST'

    ]);
}


/*
|--------------------------------------------------------------------------
| Unsupported method
|--------------------------------------------------------------------------
*/

response_json([

    'ok' => false,

    'error' => 'Method not allowed',

    'allowed' => [
        'GET',
        'POST'
    ],

    'method' => $method

], 405);
