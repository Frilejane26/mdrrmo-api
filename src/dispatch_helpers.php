<?php
declare(strict_types=1);

require_once __DIR__ . '/db_connection.php';

function mdrrmoDispatchJson(int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function mdrrmoDispatchAuthorize(string $envName): void {
    $expected = trim((string)(getenv($envName) ?: ''));
    $provided = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    if ($provided === '' && function_exists('getallheaders')) {
        foreach ((array)getallheaders() as $name => $value) {
            if (strcasecmp((string)$name, 'Authorization') === 0) {
                $provided = trim((string)$value);
                break;
            }
        }
    }
    if ($expected === '' || strlen($expected) < 32) {
        error_log('MDRRMO dispatch auth is not configured: ' . $envName);
        mdrrmoDispatchJson(503, ['success' => false, 'error' => 'service_auth_not_configured']);
    }
    if (!preg_match('/^Bearer\s+(.+)$/i', $provided, $matches) || !hash_equals($expected, trim($matches[1]))) {
        mdrrmoDispatchJson(401, ['success' => false, 'error' => 'unauthorized']);
    }
}

function mdrrmoDispatchOperator(array $input): array {
    $id = trim((string)($input['operator_id'] ?? ''));
    $label = trim((string)($input['operator_label'] ?? ''));
    if ($id === '' || strlen($id) > 200 || $label === '' || strlen($label) > 200) {
        mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_operator_identity']);
    }
    return ['id' => $id, 'label' => $label];
}

function mdrrmoDispatchDatabase(): PDO {
    return getDatabaseConnection();
}
