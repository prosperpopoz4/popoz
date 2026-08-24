<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/*
|--------------------------------------------------------------------------
| NEXORISE REAL GATEWAY HEARTBEAT API
|--------------------------------------------------------------------------
| Accepts JSON or form-data from the Windows Gateway Agent.
| Returns a stable gateway_id so the Agent can identify itself.
|--------------------------------------------------------------------------
*/

$method = $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN';

/*
|--------------------------------------------------------------------------
| GET = API health/test
|--------------------------------------------------------------------------
*/

if ($method === 'GET') {
    echo json_encode([
        'ok' => true,
        'service' => 'NEXORISE Gateway API',
        'endpoint' => 'heartbeat',
        'message' => 'POST endpoint is working',
        'method' => 'GET',
        'server_time' => date('c')
    ], JSON_UNESCAPED_SLASHES);

    exit;
}

/*
|--------------------------------------------------------------------------
| POST = REAL HEARTBEAT
|--------------------------------------------------------------------------
*/

if ($method !== 'POST') {
    http_response_code(405);

    echo json_encode([
        'ok' => false,
        'error' => 'Method not allowed',
        'allowed' => ['GET', 'POST']
    ]);

    exit;
}

/*
|--------------------------------------------------------------------------
| Read request body
|--------------------------------------------------------------------------
*/

$raw = file_get_contents('php://input');

$data = [];

if ($raw !== false && trim($raw) !== '') {
    $decoded = json_decode($raw, true);

    if (is_array($decoded)) {
        $data = $decoded;
    }
}

/*
|--------------------------------------------------------------------------
| Also support normal POST form fields
|--------------------------------------------------------------------------
*/

if (!empty($_POST)) {
    $data = array_merge($_POST, $data);
}

/*
|--------------------------------------------------------------------------
| Identify gateway
|--------------------------------------------------------------------------
*/

$agentCode =
    $data['agent_code']
    ?? $data['gateway_id']
    ?? $data['gateway_code']
    ?? $data['id']
    ?? 'UNKNOWN-GATEWAY';

$agentCode = trim((string)$agentCode);

if ($agentCode === '') {
    $agentCode = 'UNKNOWN-GATEWAY';
}

/*
|--------------------------------------------------------------------------
| Gateway ID
|--------------------------------------------------------------------------
| Keep the same ID every heartbeat.
|--------------------------------------------------------------------------
*/

$gatewayId = $agentCode;

/*
|--------------------------------------------------------------------------
| Network information sent by Agent
|--------------------------------------------------------------------------
*/

$status = $data['status'] ?? 'ONLINE';

$latency = $data['latency'] ?? null;
$loss    = $data['loss'] ?? null;

$ip =
    $_SERVER['REMOTE_ADDR']
    ?? '';

$userAgent =
    $_SERVER['HTTP_USER_AGENT']
    ?? 'NEXORISE-Gateway-Agent';

/*
|--------------------------------------------------------------------------
| Normalize status
|--------------------------------------------------------------------------
*/

$status = strtoupper(trim((string)$status));

if (!in_array($status, ['ONLINE', 'DEGRADED', 'OFFLINE'], true)) {
    $status = 'ONLINE';
}

/*
|--------------------------------------------------------------------------
| Response
|--------------------------------------------------------------------------
*/

$response = [
    'ok' => true,

    'message' => 'Heartbeat received',

    'gateway_id' => $gatewayId,

    'agent_code' => $agentCode,

    'status' => $status,

    'latency' => is_numeric($latency)
        ? (float)$latency
        : null,

    'loss' => is_numeric($loss)
        ? (float)$loss
        : null,

    'ip' => $ip,

    'received_at' => date('c'),

    'server' => 'NEXORISE-GATEWAY-API',

    'method' => 'POST'
];

http_response_code(200);

echo json_encode(
    $response,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);

exit;
