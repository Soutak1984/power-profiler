<?php
declare(strict_types=1);

ini_set('display_errors', '0');

require_once __DIR__ . '/lib/LogStore.php';

const API_KEY = 'abcd1234#@!$';

/**
 * @param array<string, mixed> $body
 */
function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $json = json_encode($body, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        $json = '{"success":false,"error":"Encode failed"}';
    }
    echo $json;
    exit;
}

function requestApiKey(): string
{
    $candidates = [
        $_SERVER['HTTP_X_API_KEY'] ?? '',
        $_SERVER['REDIRECT_HTTP_X_API_KEY'] ?? '',
    ];
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strcasecmp((string) $name, 'X-API-Key') === 0) {
                    $candidates[] = (string) $value;
                }
            }
        }
    }
    foreach ($candidates as $key) {
        $key = trim((string) $key);
        if ($key !== '') {
            return $key;
        }
    }
    return '';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $op = (string) ($_GET['op'] ?? '');
    try {
        if ($op === 'series') {
            respond(200, LogStore::query($_GET));
        }
        if ($op === 'health') {
            respond(200, LogStore::health());
        }
    } catch (InvalidArgumentException $e) {
        respond(400, ['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log($e->getMessage());
        respond(500, ['success' => false, 'error' => 'Could not read the log']);
    }
    respond(404, [
        'success' => false,
        'error' => 'Unknown request. POST a reading, or GET op=series.',
    ]);
}

if ($method !== 'POST') {
    respond(405, ['success' => false, 'error' => 'POST required']);
}

if ((string) ($_GET['op'] ?? '') === 'reset') {
    $raw = file_get_contents('php://input');
    $data = json_decode(is_string($raw) ? $raw : '', true);
    $providedKey = requestApiKey();
    if ($providedKey === '' && is_array($data)) {
        $providedKey = trim((string) ($data['api_key'] ?? ''));
    }
    if (!hash_equals(API_KEY, $providedKey)) {
        respond(401, ['success' => false, 'error' => 'Unauthorized']);
    }
    try {
        LogStore::clear();
        respond(200, ['success' => true, 'rows' => 0]);
    } catch (Throwable $e) {
        error_log($e->getMessage());
        respond(500, ['success' => false, 'error' => 'Could not clear the log']);
    }
}

$raw = file_get_contents('php://input');
$data = json_decode(is_string($raw) ? $raw : '', true);
$providedKey = requestApiKey();
if ($providedKey === '' && is_array($data)) {
    $providedKey = trim((string) ($data['api_key'] ?? ''));
}
if (!hash_equals(API_KEY, $providedKey)) {
    respond(401, ['success' => false, 'error' => 'Unauthorized']);
}
if (is_array($data)) {
    unset($data['api_key']);
}

if (!is_array($data)) {
    respond(400, ['success' => false, 'error' => 'Invalid JSON']);
}

try {
    $rows = LogStore::appendReading($data);
    respond(200, ['success' => true, 'storage' => 'csv', 'rows' => $rows]);
} catch (InvalidArgumentException $e) {
    respond(400, ['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    error_log($e->getMessage());
    respond(500, ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log($e->getMessage());
    respond(500, ['success' => false, 'error' => 'Could not store the reading']);
}
