<?php

declare(strict_types=1);

// REST API. Validation and storage come from index.php, so the web page and the API share one code path.
define('IBAN_LIB_ONLY', true);
require __DIR__ . '/index.php';

header('Content-Type: application/json');

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(int $status, string $reason, string $message): never
{
    respond($status, ['success' => false, 'reason' => $reason, 'message' => $message]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];

    // Routes: /api.php/ibans and /api.php/ibans/{contractReference}
    if (!preg_match('#^/ibans(?:/([^/]+))?$#', $_SERVER['PATH_INFO'] ?? '/', $m)) {
        fail(404, 'NOT_FOUND', 'Unknown endpoint');
    }
    $contractReference = isset($m[1]) ? urldecode($m[1]) : null;

    if ($method === 'POST' && $contractReference === null) {
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            fail(400, 'INVALID_JSON', 'The request body must be a JSON object');
        }
        [$status, $body] = register_payment($input);
        respond($status, $body);
    }

    if ($method === 'GET') {
        $records = list_payments($contractReference);
        if ($contractReference !== null && $records === []) {
            fail(404, 'NOT_FOUND', 'No records for this contract reference');
        }
        respond(200, ['success' => true, 'data' => $records]);
    }

    fail(405, 'METHOD_NOT_ALLOWED', 'Method not allowed');
} catch (Throwable $e) {
    // Log only the error type: messages could contain sensitive data such as IBANs.
    error_log('API error: ' . get_class($e));
    fail(500, 'SERVER_ERROR', 'Internal server error');
}
