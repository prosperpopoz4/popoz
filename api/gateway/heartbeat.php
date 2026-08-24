<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/bootstrap.php';

$db = db();

function nx_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

function nx_table(PDO $db, string $table): bool
{
    try {
        $q = $db->prepare("
            SELECT COUNT(*)
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
              AND table_name = ?
        ");

        $q->execute([$table]);

        return (bool)$q->fetchColumn();

    } catch (Throwable $e) {
        return false;
    }
}

function nx_col(PDO $db, string $table, string $column): bool
{
    try {
        $q = $db->prepare("
            SELECT COUNT(*)
            FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND table_name = ?
              AND column_name = ?
        ");

        $q->execute([$table, $column]);

        return (bool)$q->fetchColumn();

    } catch (Throwable $e) {
        return false;
    }
}

function nx_input(): array
{
    $raw = file_get_contents('php://input');

    if ($raw !== false && trim($raw) !== '') {

        $json = json_decode($raw, true);

        if (is_array($json)) {
            return $json;
        }
    }

    return is_array($_POST) ? $_POST : [];
}

/*
|--------------------------------------------------------------------------
| REQUEST
|--------------------------------------------------------------------------
*/

$method = strtoupper(
    $_SERVER['REQUEST_METHOD'] ?? ''
);

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'POST') {

    nx_json([
        'ok' => true,
        'service' => 'NEXORISE Gateway API',
        'endpoint' => 'heartbeat',
        'status' => 'READY',
        'method' => 'POST',
        'server_time' => date('c')
    ]);
}

/*
|--------------------------------------------------------------------------
| INPUT
|--------------------------------------------------------------------------
*/

$data = nx_input();

/*
|--------------------------------------------------------------------------
| CREDENTIALS
|--------------------------------------------------------------------------
*/

$agent = trim((string)(
    $data['agent_code']
    ?? $_SERVER['HTTP_X_NEXORISE_AGENT']
    ?? ''
));

$key = trim((string)(
    $data['api_key']
    ?? $_SERVER['HTTP_X_NEXORISE_KEY']
    ?? ''
));

$secret = trim((string)(
    $data['api_secret']
    ?? $data['secret']
    ?? $_SERVER['HTTP_X_NEXORISE_SECRET']
    ?? ''
));

$timestamp = (int)(
    $data['ts']
    ?? $_SERVER['HTTP_X_NEXORISE_TIMESTAMP']
    ?? time()
);

$signature = trim((string)(
    $data['signature']
    ?? $_SERVER['HTTP_X_NEXORISE_SIGNATURE']
    ?? ''
));

/*
|--------------------------------------------------------------------------
| REQUIRED CREDENTIALS
|--------------------------------------------------------------------------
*/

if ($agent === '' || $key === '' || $secret === '') {

    nx_json([
        'ok' => false,
        'error' => 'missing_credentials'
    ], 400);
}

/*
|--------------------------------------------------------------------------
| TIMESTAMP
|--------------------------------------------------------------------------
*/

if (abs(time() - $timestamp) > 600) {

    nx_json([
        'ok' => false,
        'error' => 'timestamp_expired'
    ], 401);
}

/*
|--------------------------------------------------------------------------
| GATEWAY AGENTS TABLE
|--------------------------------------------------------------------------
*/

if (!nx_table($db, 'gateway_agents')) {

    nx_json([
        'ok' => false,
        'error' => 'gateway_agents_missing'
    ], 500);
}

/*
|--------------------------------------------------------------------------
| FIND AGENT
|--------------------------------------------------------------------------
*/

$q = $db->prepare("
    SELECT *
    FROM gateway_agents
    WHERE agent_code = ?
      AND status <> 'REVOKED'
    LIMIT 1
");

$q->execute([$agent]);

$agentRow = $q->fetch(PDO::FETCH_ASSOC);

if (!$agentRow) {

    nx_json([
        'ok' => false,
        'error' => 'agent_not_registered',
        'agent_code' => $agent
    ], 401);
}

/*
|--------------------------------------------------------------------------
| API KEY
|--------------------------------------------------------------------------
*/

$storedKeyHash = (string)(
    $agentRow['api_key_hash'] ?? ''
);

if (
    $storedKeyHash === '' ||
    !hash_equals(
        $storedKeyHash,
        hash('sha256', $key)
    )
) {

    nx_json([
        'ok' => false,
        'error' => 'invalid_api_key'
    ], 401);
}

/*
|--------------------------------------------------------------------------
| SECRET
|--------------------------------------------------------------------------
*/

$storedSecretHash = (string)(
    $agentRow['secret_hash'] ?? ''
);

if (
    $storedSecretHash === '' ||
    !hash_equals(
        $storedSecretHash,
        hash('sha256', $secret)
    )
) {

    nx_json([
        'ok' => false,
        'error' => 'invalid_api_secret'
    ], 401);
}

/*
|--------------------------------------------------------------------------
| OPTIONAL HMAC
|--------------------------------------------------------------------------
*/

if ($signature !== '') {

    $rawBody = file_get_contents(
        'php://input'
    ) ?: '';

    $expected = hash_hmac(
        'sha256',
        (string)$timestamp . "\n" . $rawBody,
        $secret
    );

    if (!hash_equals(
        $expected,
        $signature
    )) {

        nx_json([
            'ok' => false,
            'error' => 'invalid_signature'
        ], 401);
    }
}

/*
|--------------------------------------------------------------------------
| GATEWAY ID
|--------------------------------------------------------------------------
*/

$gatewayId = (int)(
    $agentRow['gateway_id'] ?? 0
);

if (
    $gatewayId <= 0 &&
    isset($data['gateway_id']) &&
    (int)$data['gateway_id'] > 0
) {
    $gatewayId = (int)$data['gateway_id'];
}

/*
|--------------------------------------------------------------------------
| AUTO FIND SINGLE GATEWAY
|--------------------------------------------------------------------------
*/

if (
    $gatewayId <= 0 &&
    nx_table($db, 'gateways')
) {

    $count = (int)$db->query("
        SELECT COUNT(*)
        FROM gateways
    ")->fetchColumn();

    if ($count === 1) {

        $gatewayId = (int)$db->query("
            SELECT id
            FROM gateways
            ORDER BY id ASC
            LIMIT 1
        ")->fetchColumn();
    }
}

/*
|--------------------------------------------------------------------------
| SAVE GATEWAY ID INTO AGENT
|--------------------------------------------------------------------------
*/

if (
    $gatewayId > 0 &&
    nx_col(
        $db,
        'gateway_agents',
        'gateway_id'
    )
) {

    $u = $db->prepare("
        UPDATE gateway_agents
        SET gateway_id = ?
        WHERE id = ?
          AND (
              gateway_id IS NULL
              OR gateway_id = 0
          )
    ");

    $u->execute([
        $gatewayId,
        (int)$agentRow['id']
    ]);
}

/*
|--------------------------------------------------------------------------
| TELEMETRY GROUPS
|--------------------------------------------------------------------------
*/

$network = is_array(
    $data['network'] ?? null
)
    ? $data['network']
    : [];

$system = is_array(
    $data['system'] ?? null
)
    ? $data['system']
    : [];

/*
|--------------------------------------------------------------------------
| NETWORK METRICS
|--------------------------------------------------------------------------
*/

$download = (float)(
    $data['download_mbps']
    ?? $network['download_mbps']
    ?? 0
);

$upload = (float)(
    $data['upload_mbps']
    ?? $network['upload_mbps']
    ?? 0
);

$traffic = (float)(
    $data['traffic_mbps']
    ?? $network['traffic_mbps']
    ?? 0
);

$latency = (float)(
    $data['latency_ms']
    ?? $data['latency']
    ?? $network['latency_ms']
    ?? 0
);

$jitter = (float)(
    $data['jitter_ms']
    ?? $network['jitter_ms']
    ?? 0
);

$loss = (float)(
    $data['packet_loss_pct']
    ?? $data['loss']
    ?? $network['packet_loss_pct']
    ?? 0
);

/*
|--------------------------------------------------------------------------
| SYSTEM METRICS
|--------------------------------------------------------------------------
*/

$cpu = (float)(
    $data['cpu_pct']
    ?? $system['cpu_pct']
    ?? 0
);

$memory = (float)(
    $data['memory_pct']
    ?? $system['memory_pct']
    ?? 0
);

$activeUsers = (int)(
    $data['active_users']
    ?? $data['clients_count']
    ?? $network['active_users']
    ?? 0
);

/*
|--------------------------------------------------------------------------
| STATUS
|--------------------------------------------------------------------------
*/

$status = strtoupper(trim((string)(
    $data['status']
    ?? (
        ($network['online'] ?? false)
            ? 'ONLINE'
            : 'OFFLINE'
    )
)));

if (!in_array(
    $status,
    [
        'ONLINE',
        'OFFLINE',
        'DEGRADED'
    ],
    true
)) {
    $status = 'ONLINE';
}

/*
|--------------------------------------------------------------------------
| AUTOMATIC HEALTH STATUS
|--------------------------------------------------------------------------
*/

if (
    $loss > 10 ||
    $latency > 300
) {
    $status = 'DEGRADED';
}

if (
    $loss >= 100 ||
    (
        $latency <= 0 &&
        $status === 'OFFLINE'
    )
) {
    $status = 'OFFLINE';
}

/*
|--------------------------------------------------------------------------
| HEALTH SCORE
|--------------------------------------------------------------------------
*/

$health = 100;

$health -= min(
    50,
    $loss * 5
);

$health -= min(
    30,
    $latency / 10
);

if ($cpu > 80) {

    $health -= min(
        20,
        $cpu - 80
    );
}

$health = max(
    0,
    min(
        100,
        $health
    )
);

$health = round(
    $health,
    1
);

/*
|--------------------------------------------------------------------------
| CLIENT IP
|--------------------------------------------------------------------------
*/

$remoteIp = trim((string)(
    $_SERVER['REMOTE_ADDR'] ?? ''
));

/*
|--------------------------------------------------------------------------
| SAVE NETWORK METRICS
|--------------------------------------------------------------------------
*/

$metricsSaved = false;

try {

    if (
        nx_table(
            $db,
            'network_metrics'
        ) &&
        $gatewayId > 0
    ) {

        $columns = [];
        $values = [];
        $marks = [];

        $candidate = [

            'gateway_id' =>
                $gatewayId,

            'download_mbps' =>
                $download,

            'upload_mbps' =>
                $upload,

            'traffic_mbps' =>
                $traffic,

            'latency_ms' =>
                $latency,

            'jitter_ms' =>
                $jitter,

            'packet_loss_pct' =>
                $loss,

            'cpu_pct' =>
                $cpu,

            'memory_pct' =>
                $memory,

            'active_users' =>
                $activeUsers
        ];

        /*
         * Site ID
         */

        if (
            nx_col(
                $db,
                'gateways',
                'site_id'
            )
        ) {

            $x = $db->prepare("
                SELECT site_id
                FROM gateways
                WHERE id = ?
                LIMIT 1
            ");

            $x->execute([
                $gatewayId
            ]);

            $siteId =
                $x->fetchColumn();

            if (
                $siteId !== false &&
                nx_col(
                    $db,
                    'network_metrics',
                    'site_id'
                )
            ) {

                $candidate['site_id'] =
                    $siteId;
            }
        }

        foreach (
            $candidate as $column => $value
        ) {

            if (
                nx_col(
                    $db,
                    'network_metrics',
                    $column
                )
            ) {

                $columns[] = $column;
                $marks[] = '?';
                $values[] = $value;
            }
        }

        /*
         * measured_at
         */

        if (
            nx_col(
                $db,
                'network_metrics',
                'measured_at'
            )
        ) {

            $columns[] =
                'measured_at';

            $marks[] =
                'NOW()';
        }

        if ($columns) {

            $sql = "
                INSERT INTO network_metrics
                (" .
                implode(
                    ',',
                    $columns
                ) .
                ")
                VALUES
                (" .
                implode(
                    ',',
                    $marks
                ) .
                ")
            ";

            $q = $db->prepare(
                $sql
            );

            $q->execute(
                $values
            );

            $metricsSaved = true;
        }
    }

} catch (Throwable $e) {

    error_log(
        'NEXORISE HEARTBEAT METRICS ERROR: ' .
        $e->getMessage()
    );
}

/*
|--------------------------------------------------------------------------
| UPDATE GATEWAY
|--------------------------------------------------------------------------
*/

$gatewayUpdated = false;

try {

    if (
        $gatewayId > 0 &&
        nx_table(
            $db,
            'gateways'
        )
    ) {

        $sets = [];
        $values = [];

        if (
            nx_col(
                $db,
                'gateways',
                'status'
            )
        ) {

            $sets[] =
                'status = ?';

            $values[] =
                $status;
        }

        if (
            nx_col(
                $db,
                'gateways',
                'health_score'
            )
        ) {

            $sets[] =
                'health_score = ?';

            $values[] =
                $health;
        }

        if (
            nx_col(
                $db,
                'gateways',
                'last_seen_at'
            )
        ) {

            $sets[] =
                'last_seen_at = NOW()';
        }

        if (
            nx_col(
                $db,
                'gateways',
                'updated_at'
            )
        ) {

            $sets[] =
                'updated_at = NOW()';
        }

        /*
         * Local IP
         */

        if (
            !empty($data['local_ip']) &&
            nx_col(
                $db,
                'gateways',
                'local_ip'
            )
        ) {

            $sets[] =
                'local_ip = ?';

            $values[] =
                (string)$data['local_ip'];
        }

        /*
         * Public IP
         */

        if (
            !empty($data['public_ip']) &&
            nx_col(
                $db,
                'gateways',
                'public_ip'
            )
        ) {

            $sets[] =
                'public_ip = ?';

            $values[] =
                (string)$data['public_ip'];
        }

        /*
         * Management IP
         */

        if (
            !empty($data['management_ip']) &&
            nx_col(
                $db,
                'gateways',
                'management_ip'
            )
        ) {

            $sets[] =
                'management_ip = ?';

            $values[] =
                (string)$data['management_ip'];
        }

        if ($sets) {

            $values[] =
                $gatewayId;

            $q = $db->prepare("
                UPDATE gateways
                SET " .
                implode(
                    ',',
                    $sets
                ) .
                "
                WHERE id = ?
            ");

            $q->execute(
                $values
            );

            $gatewayUpdated =
                true;
        }
    }

} catch (Throwable $e) {

    error_log(
        'NEXORISE GATEWAY UPDATE ERROR: ' .
        $e->getMessage()
    );
}

/*
|--------------------------------------------------------------------------
| UPDATE AGENT
|--------------------------------------------------------------------------
*/

$agentUpdated = false;

try {

    if (
        nx_table(
            $db,
            'gateway_agents'
        )
    ) {

        $sets = [];
        $values = [];

        if (
            nx_col(
                $db,
                'gateway_agents',
                'status'
            )
        ) {

            $sets[] =
                "status = 'ACTIVE'";
        }

        if (
            nx_col(
                $db,
                'gateway_agents',
                'last_seen_at'
            )
        ) {

            $sets[] =
                'last_seen_at = NOW()';
        }

        if (
            nx_col(
                $db,
                'gateway_agents',
                'updated_at'
            )
        ) {

            $sets[] =
                'updated_at = NOW()';
        }

        if ($sets) {

            $values[] =
                (int)$agentRow['id'];

            $q = $db->prepare("
                UPDATE gateway_agents
                SET " .
                implode(
                    ',',
                    $sets
                ) .
                "
                WHERE id = ?
            ");

            $q->execute(
                $values
            );

            $agentUpdated =
                true;
        }
    }

} catch (Throwable $e) {

    error_log(
        'NEXORISE AGENT UPDATE ERROR: ' .
        $e->getMessage()
    );
}

/*
|--------------------------------------------------------------------------
| RESPONSE
|--------------------------------------------------------------------------
*/

nx_json([

    'ok' => true,

    'message' =>
        'Heartbeat received successfully',

    'agent_code' =>
        $agent,

    'gateway_id' =>
        $gatewayId,

    'status' =>
        $status,

    'health_score' =>
        $health,

    'telemetry' => [

        'download_mbps' =>
            $download,

        'upload_mbps' =>
            $upload,

        'traffic_mbps' =>
            $traffic,

        'latency_ms' =>
            $latency,

        'jitter_ms' =>
            $jitter,

        'packet_loss_pct' =>
            $loss,

        'cpu_pct' =>
            $cpu,

        'memory_pct' =>
            $memory,

        'active_users' =>
            $activeUsers
    ],

    'saved' => [

        'network_metrics' =>
            $metricsSaved,

        'gateway' =>
            $gatewayUpdated,

        'agent' =>
            $agentUpdated
    ],

    'client_ip' =>
        $remoteIp,

    'received_at' =>
        date('c')

]);
