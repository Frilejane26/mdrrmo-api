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
$action = strtolower(trim((string)($input['action'] ?? '')));
$allowedTypes = ['Ambulance', 'Fire Truck', 'Rescue Team', 'Other'];

try {
    $pdo = mdrrmoDispatchDatabase();
    if ($action === 'create') {
        $name = trim((string)($input['unit_name'] ?? ''));
        $type = trim((string)($input['responder_type'] ?? ''));
        $vehicle = trim((string)($input['vehicle_identifier'] ?? ''));
        $latRaw = $input['latitude'] ?? null;
        $lngRaw = $input['longitude'] ?? null;
        $accuracyRaw = $input['gps_accuracy'] ?? null;
        $hasLocation = $latRaw !== null && $latRaw !== '' && $lngRaw !== null && $lngRaw !== '';
        if (($latRaw !== null && $latRaw !== '' || $lngRaw !== null && $lngRaw !== '') &&
            (!$hasLocation || !is_numeric($latRaw) || !is_numeric($lngRaw) ||
             (float)$latRaw < -90 || (float)$latRaw > 90 || (float)$lngRaw < -180 || (float)$lngRaw > 180)) {
            mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_responder_gps']);
        }
        if ($accuracyRaw !== null && $accuracyRaw !== '' && (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0)) {
            mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_gps_accuracy']);
        }
        if ($name === '' || strlen($name) > 160 || !in_array($type, $allowedTypes, true) || strlen($vehicle) > 80) {
            mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_responder_details']);
        }
        $stmt = $pdo->prepare(
            "INSERT INTO public.response_units
                (unit_name, responder_type, vehicle_identifier, latitude, longitude, gps_accuracy, last_location_at)
             VALUES (:name, :type, NULLIF(:vehicle, ''), :latitude, :longitude, :accuracy,
                     CASE WHEN :has_location THEN CURRENT_TIMESTAMP ELSE NULL END)
             RETURNING responder_id, unit_name, responder_type, vehicle_identifier, latitude, longitude,
                       gps_accuracy, availability_status, is_active, created_at"
        );
        $stmt->execute([
            ':name' => $name, ':type' => $type, ':vehicle' => $vehicle,
            ':latitude' => $hasLocation ? (float)$latRaw : null,
            ':longitude' => $hasLocation ? (float)$lngRaw : null,
            ':accuracy' => ($accuracyRaw !== null && $accuracyRaw !== '') ? (float)$accuracyRaw : null,
            ':has_location' => $hasLocation ? 'true' : 'false'
        ]);
        $unit = $stmt->fetch(PDO::FETCH_ASSOC);
        error_log('MDRRMO responder registered ' . json_encode(['responder_id' => (int)$unit['responder_id'], 'operator_id' => $operator['id']]));
        mdrrmoDispatchJson(201, ['success' => true, 'unit' => $unit]);
    }

    if ($action === 'update') {
        $id = filter_var($input['responder_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string)($input['unit_name'] ?? ''));
        $type = trim((string)($input['responder_type'] ?? ''));
        $vehicle = trim((string)($input['vehicle_identifier'] ?? ''));
        $latRaw = $input['latitude'] ?? null;
        $lngRaw = $input['longitude'] ?? null;
        $accuracyRaw = $input['gps_accuracy'] ?? null;
        $hasLocation = $latRaw !== null && $latRaw !== '' && $lngRaw !== null && $lngRaw !== '';
        $active = filter_var($input['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (($latRaw !== null && $latRaw !== '' || $lngRaw !== null && $lngRaw !== '') &&
            (!$hasLocation || !is_numeric($latRaw) || !is_numeric($lngRaw) ||
             (float)$latRaw < -90 || (float)$latRaw > 90 || (float)$lngRaw < -180 || (float)$lngRaw > 180)) {
            mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_responder_gps']);
        }
        if ($accuracyRaw !== null && $accuracyRaw !== '' && (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0)) {
            mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_gps_accuracy']);
        }
        if ($id === false || $id === null || $id < 1 || $name === '' || strlen($name) > 160 ||
            !in_array($type, $allowedTypes, true) || strlen($vehicle) > 80 || $active === null) {
            mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_responder_details']);
        }
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT responder_id FROM public.response_units WHERE responder_id = :id FOR UPDATE');
        $lock->execute([':id' => $id]);
        if (!$lock->fetchColumn()) {
            $pdo->rollBack();
            mdrrmoDispatchJson(404, ['success' => false, 'error' => 'responder_not_found']);
        }
        $activeCheck = $pdo->prepare("SELECT 1 FROM public.dispatch_assignments WHERE responder_id = :id AND dispatch_status IN ('assigned','accepted','en_route','on_scene') LIMIT 1");
        $activeCheck->execute([':id' => $id]);
        if (!$active && $activeCheck->fetchColumn()) {
            $pdo->rollBack();
            mdrrmoDispatchJson(409, ['success' => false, 'error' => 'responder_has_active_assignment']);
        }
        $stmt = $pdo->prepare(
            "UPDATE public.response_units
             SET unit_name = :name, responder_type = :type, vehicle_identifier = NULLIF(:vehicle, ''),
                 latitude = :latitude, longitude = :longitude, gps_accuracy = :accuracy,
                 last_location_at = CASE WHEN :has_location THEN CURRENT_TIMESTAMP ELSE NULL END,
                 is_active = :active_flag, availability_status = CASE WHEN :inactive_flag = TRUE THEN 'out_of_service' ELSE availability_status END,
                 updated_at = CURRENT_TIMESTAMP
             WHERE responder_id = :id
             RETURNING responder_id, unit_name, responder_type, vehicle_identifier, availability_status, is_active, updated_at"
        );
        $stmt->execute([':name' => $name, ':type' => $type, ':vehicle' => $vehicle, ':latitude' => $hasLocation ? (float)$latRaw : null,
            ':longitude' => $hasLocation ? (float)$lngRaw : null,
            ':accuracy' => ($accuracyRaw !== null && $accuracyRaw !== '') ? (float)$accuracyRaw : null,
            ':has_location' => $hasLocation,
            ':active_flag' => $active, ':inactive_flag' => !$active, ':id' => $id]);
        $unit = $stmt->fetch(PDO::FETCH_ASSOC);
        $pdo->commit();
        mdrrmoDispatchJson(200, ['success' => true, 'unit' => $unit]);
    }

    if ($action === 'availability') {
        $id = filter_var($input['responder_id'] ?? null, FILTER_VALIDATE_INT);
        $status = strtolower(trim((string)($input['availability_status'] ?? '')));
        if ($id === false || $id === null || $id < 1 || !in_array($status, ['available','out_of_service','maintenance'], true)) {
            mdrrmoDispatchJson(422, ['success' => false, 'error' => 'invalid_availability_status']);
        }
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT responder_id FROM public.response_units WHERE responder_id = :id FOR UPDATE');
        $lock->execute([':id' => $id]);
        if (!$lock->fetchColumn()) {
            $pdo->rollBack();
            mdrrmoDispatchJson(404, ['success' => false, 'error' => 'responder_not_found']);
        }
        $activeCheck = $pdo->prepare("SELECT 1 FROM public.dispatch_assignments WHERE responder_id = :id AND dispatch_status IN ('assigned','accepted','en_route','on_scene') LIMIT 1");
        $activeCheck->execute([':id' => $id]);
        if ($activeCheck->fetchColumn()) {
            $pdo->rollBack();
            mdrrmoDispatchJson(409, ['success' => false, 'error' => 'responder_has_active_assignment']);
        }
        $stmt = $pdo->prepare(
            "UPDATE public.response_units SET availability_status = :status, updated_at = CURRENT_TIMESTAMP
             WHERE responder_id = :id AND is_active = TRUE
             RETURNING responder_id, unit_name, responder_type, availability_status, is_active, updated_at"
        );
        $stmt->execute([':status' => $status, ':id' => $id]);
        $unit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$unit) {
            $pdo->rollBack();
            mdrrmoDispatchJson(409, ['success' => false, 'error' => 'responder_inactive']);
        }
        $pdo->commit();
        mdrrmoDispatchJson(200, ['success' => true, 'unit' => $unit]);
    }

    mdrrmoDispatchJson(400, ['success' => false, 'error' => 'unsupported_action']);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if ($e->getCode() === '23505') mdrrmoDispatchJson(409, ['success' => false, 'error' => 'duplicate_vehicle_identifier']);
    error_log('MDRRMO responder management failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'responder_management_failed']);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('MDRRMO responder management failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'responder_management_failed']);
}
