<?php

header('Content-Type: application/json; charset=utf-8');

echo json_encode([
    'ok' => true,
    'message' => 'POST endpoint is working',
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN'
]);

exit;
