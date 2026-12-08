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
$dispatchId = filter_var($input['dispatch_id'] ?? null, FILTER_VALIDATE_INT);
$newStatus = strtolower(trim((string)($input['dispatch_status'] ?? '')));
$note = trim((string)($input['change_note'] ?? ''));
$reason = trim((string)($input['cancellation_reason'] ?? ''));
$allowed = ['accepted','en_route','on_scene','completed','cancelled'];
if ($dispatchId === false || $dispatchId === null || $dispatchId < 1 ||
    !in_array($newStatus, $allowed, true) || strlen($note) > 1000 || strlen($reason) > 1000 ||
    ($newStatus === 'cancelled' && $reason === '')) {
    mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_dispatch_status_request']);
}

try {
    $pdo = mdrrmoDispatchDatabase();
    $pdo->beginTransaction();
    $stmt = $pdo->prepare(
        'SELECT dispatch_id, incident_id, responder_id, dispatch_status
         FROM public.dispatch_assignments WHERE dispatch_id = :id FOR UPDATE'
    );
    $stmt->execute([':id' => $dispatchId]);
    $dispatch = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$dispatch) {
        $pdo->rollBack();
        mdrrmoDispatchJson(404, ['success' => false, 'error' => 'dispatch_not_found']);
    }
    $current = $dispatch['dispatch_status'];
    $transitions = [
        'assigned' => ['accepted','cancelled'],
        'accepted' => ['en_route','cancelled'],
        'en_route' => ['on_scene','cancelled'],
        'on_scene' => ['completed','cancelled']
    ];
    if (!in_array($newStatus, $transitions[$current] ?? [], true)) {
        $pdo->rollBack();
        mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_dispatch_transition', 'current_status' => $current]);
    }

    $timestampColumn = [
        'accepted' => 'accepted_at',
        'en_route' => 'en_route_at',
        'on_scene' => 'arrived_at',
        'completed' => 'completed_at',
        'cancelled' => 'cancelled_at'
    ][$newStatus];
    $sql = "UPDATE public.dispatch_assignments
            SET dispatch_status = :status, {$timestampColumn} = CURRENT_TIMESTAMP,
                cancellation_reason = NULLIF(:reason, ''), updated_at = CURRENT_TIMESTAMP
            WHERE dispatch_id = :id
            RETURNING dispatch_id, incident_id, responder_id, dispatch_status, assigned_at,
                      accepted_at, en_route_at, arrived_at, completed_at, cancelled_at";
    $update = $pdo->prepare($sql);
    $update->execute([':status' => $newStatus, ':reason' => $reason, ':id' => $dispatchId]);
    $saved = $update->fetch(PDO::FETCH_ASSOC);

    $history = $pdo->prepare(
        'INSERT INTO public.dispatch_status_history
            (dispatch_id, previous_status, new_status, changed_by, changed_by_label, change_note)
         VALUES (:dispatch_id, :previous_status, :new_status, :operator_id, :operator_label, NULLIF(:note, \'\'))'
    );
    $history->execute([
        ':dispatch_id' => $dispatchId,
        ':previous_status' => $current,
        ':new_status' => $newStatus,
        ':operator_id' => $operator['id'],
        ':operator_label' => $operator['label'],
        ':note' => $newStatus === 'cancelled' ? $reason : $note
    ]);

    if (in_array($newStatus, ['completed','cancelled'], true)) {
        $release = $pdo->prepare(
            "UPDATE public.response_units SET availability_status = 'available', updated_at = CURRENT_TIMESTAMP
             WHERE responder_id = :id AND availability_status = 'assigned'"
        );
        $release->execute([':id' => $dispatch['responder_id']]);
    }
    $pdo->commit();
    mdrrmoDispatchJson(200, ['success' => true, 'dispatch' => $saved, 'message' => 'Dispatch status was saved by an authorized operator.']);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('MDRRMO dispatch status update failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'dispatch_status_update_failed']);
}
