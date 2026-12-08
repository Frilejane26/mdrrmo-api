<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/dispatch_helpers.php';
require_once __DIR__ . '/../../../src/responder_matching.php';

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

    // Optional filters; do not turn upstream/database errors into empty success.
    $incidentType = trim((string)($_GET['incident_type'] ?? ''));
    $category = trim((string)($_GET['category'] ?? ''));
    $availability = strtolower(trim((string)($_GET['availability_status'] ?? '')));
    $activeFilter = strtolower(trim((string)($_GET['active'] ?? '')));
    $registeredCount = count($rows);
    $compatibleRows = $rows;
    if ($incidentType !== '') {
        $compatibleRows = array_values(array_filter($compatibleRows, static fn($r) =>
            mdrrmoResponderMatchesIncident((string)$r['responder_type'], $incidentType)
        ));
    }
    if ($category !== '') {
        $normalizedCategory = mdrrmoNormalizeResponderType($category);
        $compatibleRows = array_values(array_filter($compatibleRows, static fn($r) =>
            mdrrmoNormalizeResponderType((string)$r['responder_type']) === $normalizedCategory
        ));
    }
    if ($availability !== '') {
        $compatibleRows = array_values(array_filter($compatibleRows, static fn($r) =>
            strtolower((string)$r['availability_status']) === $availability
        ));
    }
    if (in_array($activeFilter, ['true','false','1','0'], true)) {
        $wantedActive = in_array($activeFilter, ['true','1'], true);
        $compatibleRows = array_values(array_filter($compatibleRows, static fn($r) => $r['is_active'] === $wantedActive));
    }
    $rules = mdrrmoResponderMatchingRules();
    $recommended = $incidentType !== '' ? ($rules[mdrrmoNormalizeIncidentType($incidentType)] ?? []) : [];
    $availableCount = count(array_filter($compatibleRows, static fn($r) => $r['is_active'] && $r['availability_status'] === 'available'));
    mdrrmoDispatchJson(200, [
        'success' => true,
        'count' => count($compatibleRows),
        'registered_count' => $registeredCount,
        'units' => $compatibleRows,
        'available_count' => $availableCount,
        'matching_rules' => $rules,
        'normalized_incident_type' => $incidentType !== '' ? mdrrmoNormalizeIncidentType($incidentType) : null,
        'recommended_responder_categories' => $recommended,
        'availability_summary' => [
            'registered' => $registeredCount,
            'compatible' => count($compatibleRows),
            'available' => $availableCount,
            'unavailable' => count(array_filter($compatibleRows, static fn($r) => !$r['is_active'] || $r['availability_status'] !== 'available'))
        ]
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO responder list failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'responder_list_failed']);
}
