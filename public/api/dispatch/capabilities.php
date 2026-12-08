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
    $required = ['response_units', 'dispatch_assignments', 'dispatch_status_history'];
    $stmt = $pdo->prepare(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
           AND table_name = ANY(:table_names)"
    );
    // Use an explicit IN list because PostgreSQL PDO does not bind array values to ANY().
    $exists = $pdo->query(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
           AND table_name IN ('response_units','dispatch_assignments','dispatch_status_history')"
    )->fetchAll(PDO::FETCH_COLUMN);
    $ready = count(array_intersect($required, $exists)) === count($required);
    if (!$ready) {
        mdrrmoDispatchJson(503, [
            'success' => false,
            'dispatch_available' => false,
            'error' => 'dispatch_schema_not_installed',
            'missing_tables' => array_values(array_diff($required, $exists))
        ]);
    }
    $counts = $pdo->query(
        "SELECT COUNT(*) FILTER (WHERE is_active = TRUE) AS active_units,
                COUNT(*) FILTER (WHERE is_active = TRUE AND availability_status = 'available') AS available_units
         FROM public.response_units"
    )->fetch(PDO::FETCH_ASSOC);
    mdrrmoDispatchJson(200, [
        'success' => true,
        'dispatch_available' => true,
        'database' => 'connected',
        'active_units' => (int)$counts['active_units'],
        'available_units' => (int)$counts['available_units'],
        'assignment_persistence' => 'postgresql'
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO dispatch capability check failed: ' . get_class($e));
    mdrrmoDispatchJson(503, ['success' => false, 'dispatch_available' => false, 'error' => 'dispatch_backend_unavailable']);
}
