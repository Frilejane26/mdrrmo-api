<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/dispatch_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    mdrrmoDispatchJson(405, ['success' => false, 'error' => 'method_not_allowed']);
}
mdrrmoDispatchAuthorize('INCIDENT_READ_TOKEN');

try {
    $pdo = mdrrmoDispatchDatabase();
    $sql = "SELECT d.dispatch_id, d.incident_id, d.responder_id, d.dispatch_status,
                   d.assigned_by, d.assigned_by_label, d.assigned_at, d.accepted_at,
                   d.en_route_at, d.arrived_at, d.completed_at, d.cancelled_at,
                   d.cancellation_reason, d.dispatch_notes,
                   r.unit_name, r.responder_type, r.vehicle_identifier, r.availability_status,
                   r.latitude AS responder_latitude, r.longitude AS responder_longitude,
                   r.gps_accuracy AS responder_gps_accuracy, r.last_location_at AS responder_location_at,
                   i.emergency_type, i.persons_affected, i.latitude, i.longitude, i.status AS incident_status
            FROM public.dispatch_assignments d
            JOIN public.response_units r ON r.responder_id = d.responder_id
            JOIN public.emergency_incidents i ON i.incident_id = d.incident_id";
    $params = [];
    if (isset($_GET['incident_id']) && $_GET['incident_id'] !== '') {
        $id = filter_var($_GET['incident_id'], FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) mdrrmoDispatchJson(400, ['success' => false, 'error' => 'invalid_incident_id']);
        $sql .= ' WHERE d.incident_id = :incident_id';
        $params[':incident_id'] = $id;
    }
    $limit = filter_var($_GET['limit'] ?? 100, FILTER_VALIDATE_INT);
    if ($limit === false || $limit === null) $limit = 100;
    $limit = max(1, min(500, $limit));
    $sql .= ' ORDER BY d.assigned_at DESC, d.dispatch_id DESC LIMIT ' . $limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        foreach (['dispatch_id','incident_id','responder_id','persons_affected'] as $field) $row[$field] = (int)$row[$field];
        foreach (['latitude','longitude','responder_latitude','responder_longitude','responder_gps_accuracy'] as $field) $row[$field] = $row[$field] === null ? null : (float)$row[$field];
    }
    unset($row);
    mdrrmoDispatchJson(200, ['success' => true, 'count' => count($rows), 'dispatches' => $rows]);
} catch (Throwable $e) {
    error_log('MDRRMO dispatch list failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'dispatch_list_failed']);
}
