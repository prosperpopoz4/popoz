<?php

declare(strict_types=1);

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
| Windows Gateway Agent -> Render
|
| POST:
|   Receives the live heartbeat and stores the latest state.
|
| GET:
|   Returns the latest stored gateway state so the InfinityFree
|   Network Control dashboard can read it.
|
| Storage:
|   Uses the PHP temporary directory so this endpoint does not depend
|   on the old InfinityFree bootstrap/database files.
|--------------------------------------------------------------------------
*/

const NX_HEARTBEAT_FILE = 'nexorise_gateway_latest_heartbeat.json';
const NX_HEARTBEAT_STALE_SECONDS = 120;

function nx_heartbeat_file(): string
{
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . NX_HEARTBEAT_FILE;
}

function nx_read_latest_heartbeat(): ?array
{
    $file = nx_heartbeat_file();

    if (!is_file($file)) {
        return null;
    }

    $raw = @file_get_contents($file);

    if ($raw === false || trim($raw) === '') {
        return null;
    }

    $data = json_decode($raw, true);

    return is_array($data) ? $data : null;
}

function nx_write_latest_heartbeat(array $data): bool
{
    $file = nx_heartbeat_file();
    $tmp = $file . '.tmp';

    $json = json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    if ($json === false) {
        return false;
    }

    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }

    return @rename($tmp, $file);
}

function nx_normalize_status(string $status): string
{
    $status = strtoupper(trim($status));

    if (!in_array($status, ['ONLINE', 'DEGRADED', 'OFFLINE'], true)) {
        return 'ONLINE';
    }

    return $status;
}

function nx_json(array $data, int $status = 200): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN'));

/*
|--------------------------------------------------------------------------
| GET = live API health + latest gateway state
|--------------------------------------------------------------------------
*/

if ($method === 'GET') {

    $latest = nx_read_latest_heartbeat();

    if (!$latest) {
        nx_json([
            'ok' => true,
            'service' => 'NEXORISE Gateway API',
            'endpoint' => 'heartbeat',
            'message' => 'Heartbeat API is working; waiting for gateway heartbeat',
            'method' => 'GET',
            'gateway_id' => null,
            'agent_code' => null,
            'status' => 'WAITING',
            'latency' => null,
            'loss' => null,
            'ip' => null,
            'received_at' => null,
            'server_time' => date('c')
        ]);
    }

    /*
     * Mark the gateway offline when its last heartbeat is too old.
     * This prevents the dashboard from showing an old ONLINE/DEGRADED
     * state forever if the Windows Agent stops.
     */
    $receivedTimestamp = isset($latest['received_unix'])
        ? (int)$latest['received_unix']
        : 0;

    $ageSeconds = $receivedTimestamp > 0
        ? max(0, time() - $receivedTimestamp)
        : null;

    if ($ageSeconds !== null && $ageSeconds > NX_HEARTBEAT_STALE_SECONDS) {
        $latest['status'] = 'OFFLINE';
        $latest['stale'] = true;
    } else {
        $latest['stale'] = false;
    }

    $latest['ok'] = true;
    $latest['service'] = 'NEXORISE Gateway API';
    $latest['endpoint'] = 'heartbeat';
    $latest['method'] = 'GET';
    $latest['age_seconds'] = $ageSeconds;
    $latest['server_time'] = date('c');

    nx_json($latest);
}

/*
|--------------------------------------------------------------------------
| POST = REAL HEARTBEAT FROM WINDOWS AGENT
|--------------------------------------------------------------------------
*/

if ($method !== 'POST') {
    nx_json([
        'ok' => false,
        'error' => 'Method not allowed',
        'allowed' => ['GET', 'POST']
    ], 405);
}

/*
|--------------------------------------------------------------------------
| Read JSON body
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

$gatewayId = $agentCode;

/*
|--------------------------------------------------------------------------
| Network information sent by Agent
|--------------------------------------------------------------------------
*/

$status = nx_normalize_status(
    (string)($data['status'] ?? 'ONLINE')
);

$latency = is_numeric($data['latency'] ?? null)
    ? (float)$data['latency']
    : null;

$loss = is_numeric($data['loss'] ?? null)
    ? (float)$data['loss']
    : null;

$ip = (string)(
    $_SERVER['REMOTE_ADDR']
    ?? ''
);

$userAgent = (string)(
    $_SERVER['HTTP_USER_AGENT']
    ?? 'NEXORISE-Gateway-Agent'
);

$receivedUnix = time();
$receivedAt = date('c');

/*
|--------------------------------------------------------------------------
| Save latest heartbeat
|--------------------------------------------------------------------------
*/

$heartbeat = [
    'gateway_id' => $gatewayId,
    'agent_code' => $agentCode,
    'status' => $status,
    'latency' => $latency,
    'loss' => $loss,
    'ip' => $ip,
    'user_agent' => $userAgent,
    'received_at' => $receivedAt,
    'received_unix' => $receivedUnix,
    'server' => 'NEXORISE-GATEWAY-API'
];

$saved = nx_write_latest_heartbeat($heartbeat);

if (!$saved) {
    /*
     * Heartbeat itself is still valid even if temporary storage fails.
     * The Agent receives HTTP 200 and can continue operating.
     */
    $storageWarning = 'latest heartbeat storage unavailable';
} else {
    $storageWarning = null;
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
    'latency' => $latency,
    'loss' => $loss,
    'ip' => $ip,
    'received_at' => $receivedAt,
    'server' => 'NEXORISE-GATEWAY-API',
    'method' => 'POST'
];

if ($storageWarning !== null) {
    $response['warning'] = $storageWarning;
}

http_response_code(200);

echo json_encode(
    $response,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);

exit;
?>
