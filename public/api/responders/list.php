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
    $includeInactive = isset($_GET['include_inactive']) && $_GET['include_inactive'] === '1';
    $sql = "SELECT r.responder_id, r.unit_name, r.responder_type, r.vehicle_identifier,
                   r.availability_status, r.latitude, r.longitude, r.gps_accuracy,
                   r.last_location_at, r.is_active, r.created_at, r.updated_at,
                   d.dispatch_id, d.incident_id AS assigned_incident_id,
                   d.dispatch_status, d.assigned_at
            FROM public.response_units r
            LEFT JOIN public.dispatch_assignments d
              ON d.responder_id = r.responder_id
             AND d.dispatch_status IN ('assigned', 'accepted', 'en_route', 'on_scene')";
    if (!$includeInactive) $sql .= ' WHERE r.is_active = TRUE';
    $sql .= ' ORDER BY r.responder_type, r.unit_name';
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['responder_id'] = (int)$row['responder_id'];
        $row['is_active'] = (bool)$row['is_active'];
        foreach (['latitude','longitude','gps_accuracy'] as $field) {
            $row[$field] = $row[$field] === null ? null : (float)$row[$field];
        }
        if ($row['dispatch_id'] !== null) $row['dispatch_id'] = (int)$row['dispatch_id'];
        if ($row['assigned_incident_id'] !== null) $row['assigned_incident_id'] = (int)$row['assigned_incident_id'];
    }
    unset($row);
    mdrrmoDispatchJson(200, [
        'success' => true,
        'count' => count($rows),
        'units' => $rows,
        'available_count' => count(array_filter($rows, static fn($r) => $r['is_active'] && $r['availability_status'] === 'available'))
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO responder list failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'responder_list_failed']);
}
