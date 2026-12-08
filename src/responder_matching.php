<?php
declare(strict_types=1);

/**
 * Authoritative emergency-to-responder capability rules.
 * Keep frontend recommendations sourced from this configuration via the
 * responder-list API; dispatch creation validates against the same functions.
 */
function mdrrmoNormalizeIncidentType(string $value): string {
    $key = strtolower(trim($value));
    $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? '';
    $key = trim($key, '_');
    $aliases = [
        'medical' => 'medical_emergency',
        'medical_emergency' => 'medical_emergency',
        'road_accident' => 'road_accident',
        'vehicular_accident' => 'road_accident',
        'traffic_accident' => 'road_accident',
        'storm' => 'storm_typhoon',
        'typhoon' => 'storm_typhoon',
        'storm_typhoon' => 'storm_typhoon',
        'storm_and_typhoon' => 'storm_typhoon'
    ];
    return $aliases[$key] ?? $key;
}

function mdrrmoNormalizeResponderType(string $value): string {
    $key = strtolower(trim($value));
    $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? '';
    $key = trim($key, '_');
    if (in_array($key, ['ambulance','medical','medical_unit'], true)) return 'ambulance';
    if (in_array($key, ['fire_truck','fire_engine','firetruck','fire_engine_unit','fire_truck_fire_engine','fire_engine_fire_truck'], true)) return 'fire_truck';
    if (in_array($key, ['rescue_team','rescue','search_and_rescue','sar_team'], true)) return 'rescue_team';
    return $key;
}

function mdrrmoResponderMatchingRules(): array {
    return [
        'medical_emergency' => ['ambulance'],
        'road_accident' => ['ambulance'],
        'fire' => ['fire_truck'],
        'flood' => ['rescue_team'],
        'landslide' => ['rescue_team'],
        'earthquake' => ['rescue_team'],
        'storm_typhoon' => ['rescue_team']
    ];
}

function mdrrmoResponderMatchesIncident(string $responderType, string $incidentType): bool {
    $incident = mdrrmoNormalizeIncidentType($incidentType);
    $responder = mdrrmoNormalizeResponderType($responderType);
    $rules = mdrrmoResponderMatchingRules();
    return in_array($responder, $rules[$incident] ?? [], true);
}
