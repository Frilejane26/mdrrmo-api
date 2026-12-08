<?php
declare(strict_types=1);

/**
 * MDRRMO Command Center - authenticated incident list.
 * GET /api/incidents/list.php
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-gjuy.hatchable.site');
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentListResponse(int $statusCode, array $payload): never {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    mdrrmoIncidentListResponse(405, ['success' => false, 'message' => 'Method not allowed.']);
}

// This token is shared only by the Render server and the Command Center
// server-side proxy. Never place it in public JavaScript or query strings.
$expectedToken = trim((string)(getenv('INCIDENT_READ_TOKEN') ?: ''));

// Apache/PHP configurations differ in how they expose Authorization.
// Check the standard server variable, common Apache rewrite variable,
// then the case-insensitive header map. Never log or return the secret.
$authorization = trim((string)(
    $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? ''
));
if ($authorization === '' && function_exists('getallheaders')) {
    $headers = getallheaders();
    if (is_array($headers)) {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string)$name, 'Authorization') === 0) {
                $authorization = trim((string)$value);
                break;
            }
        }
    }
}

if ($expectedToken === '') {
    error_log('MDRRMO incident list API: INCIDENT_READ_TOKEN is not configured.');
    mdrrmoIncidentListResponse(503, [
        'success' => false,
        'error' => 'server_auth_not_configured',
        'message' => 'The Render service is missing INCIDENT_READ_TOKEN.'
    ]);
}
if ($authorization === '') {
    mdrrmoIncidentListResponse(401, [
        'success' => false,
        'error' => 'missing_authorization_header',
        'message' => 'A Bearer authorization header is required.'
    ]);
}
if (!preg_match('/^Bearer\\s+(.+)$/i', $authorization, $matches)) {
    mdrrmoIncidentListResponse(401, [
        'success' => false,
        'error' => 'malformed_authorization_header',
        'message' => 'Use the Authorization: Bearer token format.'
    ]);
}
$providedToken = trim($matches[1]);
if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    mdrrmoIncidentListResponse(401, [
        'success' => false,
        'error' => 'invalid_bearer_token',
        'message' => 'The supplied service token was rejected.'
    ]);
}

try {
    $databaseFile = dirname(__DIR__, 3) . '/src/db_connection.php';
    if (!is_file($databaseFile) || !is_readable($databaseFile)) {
        throw new RuntimeException('Database connection helper is unavailable.');
    }
    require_once $databaseFile;
    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper is invalid.');
    }
    $pdo = getDatabaseConnection();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Database connection is unavailable.');
    }

    $sql = 'SELECT incident_id, emergency_type, description, persons_affected,
                   latitude, longitude, gps_accuracy, photo_path, status,
                   reported_at, updated_at
            FROM public.emergency_incidents WHERE 1 = 1';
    $params = [];
    if (isset($_GET['status']) && trim((string)$_GET['status']) !== '') {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string)$_GET['status']);
    }
    if (isset($_GET['type']) && trim((string)$_GET['type']) !== '') {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string)$_GET['type']);
    }
    $requestedLimit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT);
    if ($requestedLimit === false || $requestedLimit === null) $requestedLimit = 100;
    $limit = max(1, min(500, $requestedLimit));
    $sql .= ' ORDER BY reported_at DESC NULLS LAST, incident_id DESC LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($incidents as &$incident) {
        if (isset($incident['incident_id'])) $incident['incident_id'] = (int)$incident['incident_id'];
        if (isset($incident['persons_affected']) && is_numeric($incident['persons_affected'])) $incident['persons_affected'] = (int)$incident['persons_affected'];
        foreach (['latitude','longitude','gps_accuracy'] as $field) {
            if (isset($incident[$field]) && is_numeric($incident[$field])) $incident[$field] = (float)$incident[$field];
        }
    }
    unset($incident);

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident list API error: ' . get_class($e) . ': ' . $e->getMessage());
    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check Render server logs.'
    ]);
}
