<?php
declare(strict_types=1);

/**
 * MDRRMO Command Center status acknowledgement.
 * POST /api/incidents/update-status.php
 *
 * Server-to-server only. INCIDENT_WRITE_TOKEN is distinct from the read token.
 * Operator identity is supplied only by the authenticated Hatchable proxy.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function statusResponse(int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    statusResponse(405, ['success' => false, 'error' => 'method_not_allowed']);
}

$expectedToken = trim((string)(getenv('INCIDENT_WRITE_TOKEN') ?: ''));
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
    error_log('MDRRMO status update: INCIDENT_WRITE_TOKEN is not configured or too short.');
    statusResponse(503, ['success' => false, 'error' => 'write_auth_not_configured', 'message' => 'The secure write service is not configured.']);
}
if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) ||
    !hash_equals($expectedToken, trim($matches[1]))) {
    statusResponse(401, ['success' => false, 'error' => 'unauthorized', 'message' => 'A valid service authorization is required.']);
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) statusResponse(400, ['success' => false, 'error' => 'invalid_json']);
$incidentId = filter_var($input['incident_id'] ?? null, FILTER_VALIDATE_INT);
$operatorId = trim((string)($input['operator_id'] ?? ''));
$operatorLabel = trim((string)($input['operator_label'] ?? ''));
if ($incidentId === false || $incidentId === null || $incidentId < 1) {
    statusResponse(422, ['success' => false, 'error' => 'invalid_incident_id']);
}
if ($operatorId === '' || strlen($operatorId) > 200 || $operatorLabel === '' || strlen($operatorLabel) > 200) {
    statusResponse(422, ['success' => false, 'error' => 'invalid_operator_identity']);
}

try {
    require_once __DIR__ . '/../../../src/db_connection.php';
    $pdo = getDatabaseConnection();

    // Audit is separate from incident data and is created non-destructively.
    $pdo->exec("CREATE TABLE IF NOT EXISTS public.incident_status_history (
        history_id BIGSERIAL PRIMARY KEY,
        incident_id BIGINT NOT NULL,
        previous_status TEXT NOT NULL,
        new_status TEXT NOT NULL,
        operator_id TEXT NOT NULL,
        operator_label TEXT NOT NULL,
        changed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (incident_id, new_status)
    )");

    $pdo->beginTransaction();
    $find = $pdo->prepare('SELECT incident_id, status FROM public.emergency_incidents WHERE incident_id = :id FOR UPDATE');
    $find->execute([':id' => $incidentId]);
    $incident = $find->fetch(PDO::FETCH_ASSOC);
    if (!$incident) {
        $pdo->rollBack();
        statusResponse(404, ['success' => false, 'error' => 'incident_not_found']);
    }

    $current = strtolower(trim((string)$incident['status']));
    if ($current === 'acknowledged') {
        $audit = $pdo->prepare("SELECT changed_at, operator_label FROM public.incident_status_history WHERE incident_id = :id AND new_status = 'acknowledged' LIMIT 1");
        $audit->execute([':id' => $incidentId]);
        $existing = $audit->fetch(PDO::FETCH_ASSOC) ?: null;
        $pdo->commit();
        statusResponse(200, [
            'success' => true,
            'already_acknowledged' => true,
            'incident_id' => (int)$incidentId,
            'status' => 'acknowledged',
            'acknowledged_at' => $existing['changed_at'] ?? null,
            'acknowledged_by' => $existing['operator_label'] ?? null
        ]);
    }
    if ($current !== 'reported') {
        $pdo->rollBack();
        statusResponse(409, ['success' => false, 'error' => 'invalid_status_transition', 'status' => $current]);
    }

    $update = $pdo->prepare("UPDATE public.emergency_incidents SET status = 'acknowledged', updated_at = CURRENT_TIMESTAMP WHERE incident_id = :id AND LOWER(status) = 'reported' RETURNING incident_id, status, updated_at");
    $update->execute([':id' => $incidentId]);
    $saved = $update->fetch(PDO::FETCH_ASSOC);
    if (!$saved) {
        $pdo->rollBack();
        statusResponse(409, ['success' => false, 'error' => 'concurrent_status_change']);
    }

    $history = $pdo->prepare("INSERT INTO public.incident_status_history (incident_id, previous_status, new_status, operator_id, operator_label) VALUES (:id, :previous, 'acknowledged', :operator_id, :operator_label) ON CONFLICT (incident_id, new_status) DO NOTHING");
    $history->execute([
        ':id' => $incidentId,
        ':previous' => (string)$incident['status'],
        ':operator_id' => $operatorId,
        ':operator_label' => $operatorLabel
    ]);
    $pdo->commit();

    statusResponse(200, [
        'success' => true,
        'already_acknowledged' => false,
        'incident_id' => (int)$saved['incident_id'],
        'status' => 'acknowledged',
        'acknowledged_at' => $saved['updated_at'],
        'acknowledged_by' => $operatorLabel
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('MDRRMO status update failed: ' . get_class($e) . ': ' . $e->getMessage());
    statusResponse(500, ['success' => false, 'error' => 'status_update_failed', 'message' => 'The incident status could not be saved. Check the Render service logs.']);
}
