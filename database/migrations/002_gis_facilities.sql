CREATE TABLE IF NOT EXISTS public.gis_facilities (
  facility_id BIGSERIAL PRIMARY KEY,
  source_id VARCHAR(180) NOT NULL UNIQUE,
  facility_category VARCHAR(40) NOT NULL CHECK (facility_category IN ('shelter','fire_station','health_facility')),
  facility_name VARCHAR(180) NOT NULL,
  latitude DOUBLE PRECISION NOT NULL,
  longitude DOUBLE PRECISION NOT NULL,
  barangay VARCHAR(100) NOT NULL,
  official_source VARCHAR(500),
  verification_status VARCHAR(20) NOT NULL DEFAULT 'unverified'
    CHECK (verification_status IN ('unverified','verified','rejected')),
  operational_status VARCHAR(30) NOT NULL DEFAULT 'unknown'
    CHECK (operational_status IN ('unknown','operational','temporarily_unavailable','closed')),
  capacity INTEGER,
  occupancy INTEGER,
  contact_information VARCHAR(180),
  last_verified_at TIMESTAMPTZ,
  verification_notes TEXT,
  updated_by_id VARCHAR(200) NOT NULL,
  updated_by_label VARCHAR(200) NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CHECK (latitude BETWEEN 10.20 AND 10.36),
  CHECK (longitude BETWEEN 124.88 AND 125.02),
  CHECK (capacity IS NULL OR capacity >= 0),
  CHECK (occupancy IS NULL OR occupancy >= 0),
  CHECK (capacity IS NULL OR occupancy IS NULL OR occupancy <= capacity),
  CHECK (verification_status <> 'verified' OR
    (official_source IS NOT NULL AND length(trim(official_source)) > 0 AND last_verified_at IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS idx_gis_facilities_category ON public.gis_facilities (facility_category);
CREATE INDEX IF NOT EXISTS idx_gis_facilities_barangay ON public.gis_facilities (barangay);
CREATE TABLE IF NOT EXISTS public.gis_facility_audit (
  audit_id BIGSERIAL PRIMARY KEY,
  facility_id BIGINT NOT NULL REFERENCES public.gis_facilities(facility_id),
  action VARCHAR(20) NOT NULL CHECK (action IN ('created','updated')),
  changed_by_id VARCHAR(200) NOT NULL,
  changed_by_label VARCHAR(200) NOT NULL,
  changed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
  before_state JSONB,
  after_state JSONB NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_gis_facility_audit_time
  ON public.gis_facility_audit (facility_id, changed_at DESC);