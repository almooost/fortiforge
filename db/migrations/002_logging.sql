BEGIN;

CREATE TABLE IF NOT EXISTS schedule_runs (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    schedule_id BIGINT REFERENCES schedule_drafts(id) ON DELETE SET NULL,
    device_id BIGINT NOT NULL REFERENCES devices(id),
    status VARCHAR(20) NOT NULL CHECK (status IN ('queued', 'running', 'succeeded', 'failed', 'rolled_back')),
    started_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS schedule_run_notes (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    run_id BIGINT NOT NULL REFERENCES schedule_runs(id),
    author VARCHAR(120) NOT NULL,
    body VARCHAR(4000) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS log_entries (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    occurred_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    category VARCHAR(8) NOT NULL CHECK (category IN ('audit', 'schedule')),
    actor VARCHAR(120) NOT NULL,
    message VARCHAR(250) NOT NULL
);

CREATE TABLE IF NOT EXISTS log_entry_tenants (
    log_id BIGINT NOT NULL REFERENCES log_entries(id) ON DELETE CASCADE,
    tenant_id BIGINT NOT NULL REFERENCES tenants(id),
    PRIMARY KEY (log_id, tenant_id)
);

CREATE TABLE IF NOT EXISTS log_entry_devices (
    log_id BIGINT NOT NULL REFERENCES log_entries(id) ON DELETE CASCADE,
    device_id BIGINT NOT NULL REFERENCES devices(id),
    PRIMARY KEY (log_id, device_id)
);

CREATE INDEX IF NOT EXISTS log_entries_category_time_idx ON log_entries (category, occurred_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS log_entry_tenants_filter_idx ON log_entry_tenants (tenant_id, log_id);
CREATE INDEX IF NOT EXISTS log_entry_devices_filter_idx ON log_entry_devices (device_id, log_id);

COMMIT;
