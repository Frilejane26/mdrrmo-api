<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/dispatch_helpers.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','POST'], true)) {
    header('Allow: GET, POST, OPTIONS');
    mdrrmoDispatchJson(405, ['success'=>false,'error'=>'method_not_allowed']);
}
$method = $_SERVER['REQUEST_METHOD'];
mdrrmoDispatchAuthorize($method === 'GET' ? 'INCIDENT_READ_TOKEN' : 'INCIDENT_WRITE_TOKEN');
$input = [];
$operator = ['id'=>'system','label'=>'MDRRMO Command Center'];
if ($method === 'POST') {
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) mdrrmoDispatchJson(400, ['success'=>false,'error'=>'invalid_json']);
    $operator = mdrrmoDispatchOperator($input);
}
try {
    $pdo = mdrrmoDispatchDatabase();
    if ($method === 'GET') {
        $stmt = $pdo->query(
            'SELECT facility_id, source_id, facility_category, facility_name, latitude, longitude,
                    barangay, official_source, verification_status, operational_status, capacity,
                    occupancy, contact_information, last_verified_at, verification_notes,
                    updated_by_label, created_at, updated_at
             FROM public.gis_facilities
             ORDER BY facility_category, facility_name'
        );
        mdrrmoDispatchJson(200, ['success'=>true,'facilities'=>$stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }
    $sourceId = trim((string)($input['source_id'] ?? ''));
    $category = trim((string)($input['facility_category'] ?? ''));
    $name = trim((string)($input['facility_name'] ?? ''));
    $barangay = trim((string)($input['barangay'] ?? ''));
    $source = trim((string)($input['official_source'] ?? ''));
    $verification = strtolower(trim((string)($input['verification_status'] ?? 'unverified')));
    $operation = strtolower(trim((string)($input['operational_status'] ?? 'unknown')));
    $latRaw = $input['latitude'] ?? null;
    $lngRaw = $input['longitude'] ?? null;
    $capacityRaw = $input['capacity'] ?? null;
    $occupancyRaw = $input['occupancy'] ?? null;
    $contact = trim((string)($input['contact_information'] ?? ''));
    $dateRaw = trim((string)($input['last_verified_at'] ?? ''));
    $notes = trim((string)($input['verification_notes'] ?? ''));
    $categories = ['shelter','fire_station','health_facility'];
    $verifications = ['unverified','verified','rejected'];
    $operations = ['unknown','operational','temporarily_unavailable','closed'];
    $lat = is_numeric($latRaw) ? (float)$latRaw : NAN;
    $lng = is_numeric($lngRaw) ? (float)$lngRaw : NAN;
    $capacity = ($capacityRaw === null || $capacityRaw === '') ? null : filter_var($capacityRaw, FILTER_VALIDATE_INT);
    $occupancy = ($occupancyRaw === null || $occupancyRaw === '') ? null : filter_var($occupancyRaw, FILTER_VALIDATE_INT);
    $verifiedAt = null;
    if ($dateRaw !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw);
        if ($date && $date->format('Y-m-d') === $dateRaw) $verifiedAt = $date->format('Y-m-d 00:00:00P');
    }
    if ($sourceId === '' || strlen($sourceId)>180 || !in_array($category,$categories,true) ||
        $name === '' || strlen($name)>180 || $barangay === '' || strlen($barangay)>100 ||
        !is_finite($lat) || $lat<10.20 || $lat>10.36 || !is_finite($lng) || $lng<124.88 || $lng>125.02 ||
        !in_array($verification,$verifications,true) || !in_array($operation,$operations,true) ||
        ($capacityRaw!==null && $capacityRaw!=='' && ($capacity===false || $capacity<0)) ||
        ($occupancyRaw!==null && $occupancyRaw!=='' && ($occupancy===false || $occupancy<0)) ||
        ($capacity!==null && $occupancy!==null && $occupancy>$capacity) ||
        ($dateRaw!=='' && $verifiedAt===null) ||
        ($verification==='verified' && ($source==='' || $verifiedAt===null)) ||
        strlen($source)>500 || strlen($contact)>180 || strlen($notes)>4000) {
        mdrrmoDispatchJson(422, ['success'=>false,'error'=>'invalid_facility_verification_data']);
    }
    $pdo->beginTransaction();
    $priorStmt=$pdo->prepare('SELECT * FROM public.gis_facilities WHERE source_id=:source_id FOR UPDATE');
    $priorStmt->execute([':source_id'=>$sourceId]);
    $before=$priorStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $stmt=$pdo->prepare(
        'INSERT INTO public.gis_facilities
         (source_id,facility_category,facility_name,latitude,longitude,barangay,official_source,
          verification_status,operational_status,capacity,occupancy,contact_information,last_verified_at,
          verification_notes,updated_by_id,updated_by_label)
         VALUES (:source_id,:category,:name,:lat,:lng,:barangay,:source,:verification,:operation,
                 :capacity,:occupancy,:contact,:verified_at,:notes,:operator_id,:operator_label)
         ON CONFLICT (source_id) DO UPDATE SET
          facility_category=EXCLUDED.facility_category,facility_name=EXCLUDED.facility_name,
          latitude=EXCLUDED.latitude,longitude=EXCLUDED.longitude,barangay=EXCLUDED.barangay,
          official_source=EXCLUDED.official_source,verification_status=EXCLUDED.verification_status,
          operational_status=EXCLUDED.operational_status,capacity=EXCLUDED.capacity,occupancy=EXCLUDED.occupancy,
          contact_information=EXCLUDED.contact_information,last_verified_at=EXCLUDED.last_verified_at,
          verification_notes=EXCLUDED.verification_notes,updated_by_id=EXCLUDED.updated_by_id,
          updated_by_label=EXCLUDED.updated_by_label,updated_at=CURRENT_TIMESTAMP
         RETURNING *'
    );
    $stmt->execute([
        ':source_id'=>$sourceId,':category'=>$category,':name'=>$name,':lat'=>$lat,':lng'=>$lng,
        ':barangay'=>$barangay,':source'=>$source!==''?$source:null,':verification'=>$verification,
        ':operation'=>$operation,':capacity'=>$capacity,':occupancy'=>$occupancy,
        ':contact'=>$contact!==''?$contact:null,':verified_at'=>$verifiedAt,
        ':notes'=>$notes!==''?$notes:null,':operator_id'=>$operator['id'],':operator_label'=>$operator['label']
    ]);
    $facility=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$facility) throw new RuntimeException('Facility write did not return a row.');
    $audit=$pdo->prepare(
        'INSERT INTO public.gis_facility_audit
         (facility_id,action,changed_by_id,changed_by_label,before_state,after_state)
         VALUES (:id,:action,:operator_id,:operator_label,CAST(:before AS jsonb),CAST(:after AS jsonb))'
    );
    $audit->execute([
        ':id'=>$facility['facility_id'],':action'=>$before?'updated':'created',
        ':operator_id'=>$operator['id'],':operator_label'=>$operator['label'],
        ':before'=>$before===null?null:json_encode($before,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE),
        ':after'=>json_encode($facility,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)
    ]);
    $pdo->commit();
    mdrrmoDispatchJson(200,['success'=>true,'facility'=>$facility]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('MDRRMO facility management failed: '.get_class($e));
    mdrrmoDispatchJson(500,['success'=>false,'error'=>'facility_management_failed']);
}