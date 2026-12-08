<?php
declare(strict_types=1);

/**
 * Read-only MDRRMO dispatch schema capability probe.
 * GET /api/dispatch/capabilities.php
 *
 * Protected by INCIDENT_READ_TOKEN. Returns schema metadata only; never row data.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function dispatchProbeResponse(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    dispatchProbeResponse(405, ['success' => false, 'error' => 'method_not_allowed']);
}

$expectedToken = trim((string)(getenv('INCIDENT_READ_TOKEN') ?: ''));
$authorization = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
if ($authorization === '' && function_exists('getallheaders')) {
    foreach ((array)getallheaders() as $name => $value) {
        if (strcasecmp((string)$name, 'Authorization') === 0) {
            $authorization = trim((string)$value);
            break;
        }
    }
}
if ($expectedToken === '' || strlen($expectedToken) < 32) {
    dispatchProbeResponse(503, ['success' => false, 'error' => 'read_auth_not_configured']);
}
if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) ||
    !hash_equals($expectedToken, trim($matches[1]))) {
    dispatchProbeResponse(401, ['success' => false, 'error' => 'unauthorized']);
}

try {
    require_once __DIR__ . '/../../../src/db_connection.php';
    $pdo = getDatabaseConnection();

    $tables = $pdo->query(
        "SELECT table_name
         FROM information_schema.tables
         WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
         ORDER BY table_name"
    )->fetchAll(PDO::FETCH_COLUMN);

    $columns = $pdo->query(
        "SELECT table_name, column_name, data_type, is_nullable, column_default
         FROM information_schema.columns
         WHERE table_schema = 'public'
         ORDER BY table_name, ordinal_position"
    )->fetchAll(PDO::FETCH_ASSOC);

    $indexes = $pdo->query(
        "SELECT tablename AS table_name, indexname AS index_name, indexdef AS definition
         FROM pg_indexes WHERE schemaname = 'public'
         ORDER BY tablename, indexname"
    )->fetchAll(PDO::FETCH_ASSOC);

    $constraints = $pdo->query(
        "SELECT tc.table_name, tc.constraint_name, tc.constraint_type
         FROM information_schema.table_constraints tc
         WHERE tc.table_schema = 'public'
         ORDER BY tc.table_name, tc.constraint_name"
    )->fetchAll(PDO::FETCH_ASSOC);

    dispatchProbeResponse(200, [
        'success' => true,
        'database' => 'connected',
        'tables' => $tables,
        'columns' => $columns,
        'indexes' => $indexes,
        'constraints' => $constraints,
        'checked_at' => gmdate('c')
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO dispatch capability probe failed: ' . get_class($e));
    dispatchProbeResponse(500, ['success' => false, 'error' => 'schema_probe_failed']);
}
