CREATE TABLE IF NOT EXISTS public.schema_migrations (
    version TEXT PRIMARY KEY,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS public.response_units (
    responder_id BIGSERIAL PRIMARY KEY,
    unit_name VARCHAR(160) NOT NULL,
    responder_type VARCHAR(40) NOT NULL CHECK (responder_type IN ('Ambulance', 'Fire Truck', 'Rescue Team', 'Other')),
    vehicle_identifier VARCHAR(80),
    availability_status VARCHAR(24) NOT NULL DEFAULT 'available'
        CHECK (availability_status IN ('available', 'assigned', 'out_of_service', 'maintenance')),
    latitude DOUBLE PRECISION,
    longitude DOUBLE PRECISION,
    gps_accuracy DOUBLE PRECISION,
    last_location_at TIMESTAMPTZ,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK ((latitude IS NULL AND longitude IS NULL) OR
           (latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180)),
    CHECK (gps_accuracy IS NULL OR gps_accuracy >= 0)
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_response_units_vehicle_identifier
    ON public.response_units (vehicle_identifier)
    WHERE vehicle_identifier IS NOT NULL AND vehicle_identifier <> '';

CREATE INDEX IF NOT EXISTS idx_response_units_active_status
    ON public.response_units (is_active, availability_status, responder_type);

CREATE TABLE IF NOT EXISTS public.dispatch_assignments (
    dispatch_id BIGSERIAL PRIMARY KEY,
    incident_id BIGINT NOT NULL REFERENCES public.emergency_incidents (incident_id),
    responder_id BIGINT NOT NULL REFERENCES public.response_units (responder_id),
    dispatch_status VARCHAR(24) NOT NULL DEFAULT 'assigned'
        CHECK (dispatch_status IN ('assigned', 'accepted', 'en_route', 'on_scene', 'completed', 'cancelled')),
    assigned_by TEXT NOT NULL,
    assigned_by_label VARCHAR(200) NOT NULL,
    assigned_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at TIMESTAMPTZ,
    en_route_at TIMESTAMPTZ,
    arrived_at TIMESTAMPTZ,
    completed_at TIMESTAMPTZ,
    cancelled_at TIMESTAMPTZ,
    cancellation_reason TEXT,
    dispatch_notes TEXT,
    idempotency_key VARCHAR(120) NOT NULL UNIQUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_dispatch_one_active_per_responder
    ON public.dispatch_assignments (responder_id)
    WHERE dispatch_status IN ('assigned', 'accepted', 'en_route', 'on_scene');

CREATE INDEX IF NOT EXISTS idx_dispatch_assignments_incident_time
    ON public.dispatch_assignments (incident_id, assigned_at DESC);

CREATE INDEX IF NOT EXISTS idx_dispatch_assignments_responder_time
    ON public.dispatch_assignments (responder_id, assigned_at DESC);

CREATE TABLE IF NOT EXISTS public.dispatch_status_history (
    history_id BIGSERIAL PRIMARY KEY,
    dispatch_id BIGINT NOT NULL REFERENCES public.dispatch_assignments (dispatch_id),
    previous_status VARCHAR(24),
    new_status VARCHAR(24) NOT NULL,
    changed_by TEXT NOT NULL,
    changed_by_label VARCHAR(200) NOT NULL,
    change_note TEXT,
    changed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_dispatch_status_history_dispatch_time
    ON public.dispatch_status_history (dispatch_id, changed_at DESC);
