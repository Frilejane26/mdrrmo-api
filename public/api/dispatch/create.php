<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/dispatch_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    mdrrmoDispatchJson(405, ['success' => false, 'error' => 'method_not_allowed']);
}
mdrrmoDispatchAuthorize('INCIDENT_WRITE_TOKEN');
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) mdrrmoDispatchJson(400, ['success' => false, 'error' => 'invalid_json']);
$operator = mdrrmoDispatchOperator($input);
$incidentId = filter_var($input['incident_id'] ?? null, FILTER_VALIDATE_INT);
$responderId = filter_var($input['responder_id'] ?? null, FILTER_VALIDATE_INT);
$idempotencyKey = trim((string)($input['idempotency_key'] ?? ''));
$notes = trim((string)($input['dispatch_notes'] ?? ''));
if ($incidentId === false || $incidentId === null || $incidentId < 1 ||
    $responderId === false || $responderId === null || $responderId < 1 ||
    !preg_match('/^[A-Za-z0-9._:-]{16,120}$/', $idempotencyKey) || strlen($notes) > 2000) {
    mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_dispatch_request']);
}

try {
    $pdo = mdrrmoDispatchDatabase();
    $pdo->beginTransaction();

    $existing = $pdo->prepare(
        'SELECT d.dispatch_id, d.incident_id, d.responder_id, d.dispatch_status, d.assigned_at,
                d.assigned_by, d.assigned_by_label, r.unit_name, r.responder_type, r.availability_status
         FROM public.dispatch_assignments d
         JOIN public.response_units r ON r.responder_id = d.responder_id
         WHERE d.idempotency_key = :key'
    );
    $existing->execute([':key' => $idempotencyKey]);
    $prior = $existing->fetch(PDO::FETCH_ASSOC);
    if ($prior) {
        if ((int)$prior['incident_id'] !== $incidentId || (int)$prior['responder_id'] !== $responderId) {
            $pdo->rollBack();
            mdrrmoDispatchJson(409, ['success' => false, 'error' => 'idempotency_key_conflict']);
        }
        $pdo->commit();
        mdrrmoDispatchJson(200, [
            'success' => true,
            'already_saved' => true,
            'message' => 'The existing dispatch assignment was verified.',
            'dispatch' => [
                'dispatch_id' => (int)$prior['dispatch_id'],
                'incident_id' => (int)$prior['incident_id'],
                'responder_id' => (int)$prior['responder_id'],
                'unit_name' => $prior['unit_name'],
                'responder_type' => $prior['responder_type'],
                'dispatch_status' => $prior['dispatch_status'],
                'assigned_at' => $prior['assigned_at'],
                'assigned_by' => $prior['assigned_by_label']
            ],
            'incident' => ['incident_id' => $incidentId, 'status' => 'acknowledged'],
            'responder' => ['responder_id' => $responderId, 'availability_status' => $prior['availability_status']]
        ]);
    }

    $incidentStmt = $pdo->prepare('SELECT incident_id, emergency_type, status FROM public.emergency_incidents WHERE incident_id = :id FOR UPDATE');
    $incidentStmt->execute([':id' => $incidentId]);
    $incident = $incidentStmt->fetch(PDO::FETCH_ASSOC);
    if (!$incident) {
        $pdo->rollBack();
        mdrrmoDispatchJson(404, ['success' => false, 'error' => 'incident_not_found']);
    }
    $incidentStatus = strtolower(trim((string)$incident['status']));
    $incidentType = strtolower(trim((string)($incident['emergency_type'] ?? '')));
    if ($incidentStatus !== 'acknowledged') {
        $pdo->rollBack();
        mdrrmoDispatchJson(422, [
            'success' => false,
            'error' => 'incident_not_eligible_for_dispatch',
            'incident_status' => $incidentStatus,
            'message' => 'Acknowledge the incident before assigning a response unit.'
        ]);
    }

    // Recheck the idempotency key after locking the incident. This closes the
    // race where two retries both passed the first lookup before either committed.
    $retryCheck = $pdo->prepare(
        'SELECT d.dispatch_id, d.incident_id, d.responder_id, d.dispatch_status, d.assigned_at,
                d.assigned_by_label, r.unit_name, r.responder_type, r.availability_status
         FROM public.dispatch_assignments d
         JOIN public.response_units r ON r.responder_id = d.responder_id
         WHERE d.idempotency_key = :key'
    );
    $retryCheck->execute([':key' => $idempotencyKey]);
    $retryPrior = $retryCheck->fetch(PDO::FETCH_ASSOC);
    if ($retryPrior) {
        if ((int)$retryPrior['incident_id'] !== $incidentId || (int)$retryPrior['responder_id'] !== $responderId) {
            $pdo->rollBack();
            mdrrmoDispatchJson(409, ['success' => false, 'error' => 'idempotency_key_conflict']);
        }
        $pdo->commit();
        mdrrmoDispatchJson(200, [
            'success' => true,
            'already_saved' => true,
            'message' => 'The existing dispatch assignment was verified.',
            'dispatch' => [
                'dispatch_id' => (int)$retryPrior['dispatch_id'],
                'incident_id' => (int)$retryPrior['incident_id'],
                'responder_id' => (int)$retryPrior['responder_id'],
                'unit_name' => $retryPrior['unit_name'],
                'responder_type' => $retryPrior['responder_type'],
                'dispatch_status' => $retryPrior['dispatch_status'],
                'assigned_at' => $retryPrior['assigned_at'],
                'assigned_by' => $retryPrior['assigned_by_label']
            ],
            'incident' => ['incident_id' => $incidentId, 'status' => $incidentStatus],
            'responder' => ['responder_id' => $responderId, 'availability_status' => $retryPrior['availability_status']]
        ]);
    }

    $responderStmt = $pdo->prepare(
        'SELECT responder_id, unit_name, responder_type, availability_status, is_active
         FROM public.response_units WHERE responder_id = :id FOR UPDATE'
    );
    $responderStmt->execute([':id' => $responderId]);
    $responder = $responderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$responder) {
        $pdo->rollBack();
        mdrrmoDispatchJson(404, ['success' => false, 'error' => 'responder_not_found']);
    }
    if (!(bool)$responder['is_active'] || $responder['availability_status'] !== 'available') {
        $pdo->rollBack();
        mdrrmoDispatchJson(409, [
            'success' => false,
            'error' => 'responder_unavailable',
            'availability_status' => $responder['availability_status']
        ]);
    }

    // Match the emergency category to the response unit's actual capability.
    // Unknown unit or incident categories fail closed instead of allowing an unsafe guess.
    $unitType = strtolower(trim((string)$responder['responder_type']));
    $supportedIncidentTypes = [];
    if (str_contains($unitType, 'ambulance') || str_contains($unitType, 'medical')) {
        $supportedIncidentTypes = ['medical emergency', 'road accident', 'vehicular accident'];
    } elseif (str_contains($unitType, 'fire')) {
        $supportedIncidentTypes = ['fire'];
    } elseif (str_contains($unitType, 'rescue')) {
        $supportedIncidentTypes = ['flood', 'landslide', 'earthquake', 'storm/typhoon', 'typhoon', 'storm'];
    }
    if (!in_array($incidentType, $supportedIncidentTypes, true)) {
        $pdo->rollBack();
        mdrrmoDispatchJson(422, [
            'success' => false,
            'error' => 'responder_not_qualified_for_incident',
            'incident_type' => $incident['emergency_type'],
            'responder_type' => $responder['responder_type'],
            'supported_incident_types' => $supportedIncidentTypes,
            'message' => 'This response unit is not configured for this incident category. Select a qualified available unit.'
        ]);
    }

    $insert = $pdo->prepare(
        "INSERT INTO public.dispatch_assignments
            (incident_id, responder_id, dispatch_status, assigned_by, assigned_by_label, dispatch_notes, idempotency_key)
         VALUES (:incident_id, :responder_id, 'assigned', :operator_id, :operator_label, NULLIF(:notes, ''), :idempotency_key)
         RETURNING dispatch_id, incident_id, responder_id, dispatch_status, assigned_at"
    );
    $insert->execute([
        ':incident_id' => $incidentId,
        ':responder_id' => $responderId,
        ':operator_id' => $operator['id'],
        ':operator_label' => $operator['label'],
        ':notes' => $notes,
        ':idempotency_key' => $idempotencyKey
    ]);
    $saved = $insert->fetch(PDO::FETCH_ASSOC);

    $updateResponder = $pdo->prepare(
        "UPDATE public.response_units SET availability_status = 'assigned', updated_at = CURRENT_TIMESTAMP
         WHERE responder_id = :id AND is_active = TRUE AND availability_status = 'available'"
    );
    $updateResponder->execute([':id' => $responderId]);
    if ($updateResponder->rowCount() !== 1) {
        $pdo->rollBack();
        mdrrmoDispatchJson(409, ['success' => false, 'error' => 'responder_availability_changed']);
    }

    $history = $pdo->prepare(
        "INSERT INTO public.dispatch_status_history
            (dispatch_id, previous_status, new_status, changed_by, changed_by_label, change_note)
         VALUES (:dispatch_id, NULL, 'assigned', :operator_id, :operator_label, 'Assignment recorded; awaiting responder confirmation.')"
    );
    $history->execute([
        ':dispatch_id' => $saved['dispatch_id'],
        ':operator_id' => $operator['id'],
        ':operator_label' => $operator['label']
    ]);

    $pdo->commit();
    mdrrmoDispatchJson(201, [
        'success' => true,
        'already_saved' => false,
        'message' => 'Dispatch assignment successfully recorded.',
        'dispatch' => [
            'dispatch_id' => (int)$saved['dispatch_id'],
            'incident_id' => (int)$saved['incident_id'],
            'responder_id' => (int)$saved['responder_id'],
            'unit_name' => $responder['unit_name'],
            'responder_type' => $responder['responder_type'],
            'dispatch_status' => 'assigned',
            'assigned_at' => $saved['assigned_at'],
            'assigned_by' => $operator['label']
        ],
        'incident' => ['incident_id' => $incidentId, 'status' => $incidentStatus],
        'responder' => ['responder_id' => $responderId, 'availability_status' => 'assigned']
    ]);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if ($e->getCode() === '23505') mdrrmoDispatchJson(409, ['success' => false, 'error' => 'responder_already_assigned_or_duplicate_request']);
    error_log('MDRRMO dispatch create failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'dispatch_save_failed']);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('MDRRMO dispatch create failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'dispatch_save_failed']);
}
