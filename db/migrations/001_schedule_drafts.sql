BEGIN;

CREATE TABLE IF NOT EXISTS collections (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    kind VARCHAR(5) NOT NULL CHECK (kind IN ('group', 'tag')),
    name VARCHAR(120) NOT NULL,
    UNIQUE (kind, name)
);

CREATE TABLE IF NOT EXISTS collection_devices (
    collection_id BIGINT NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
    device_id BIGINT NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
    PRIMARY KEY (collection_id, device_id)
);

CREATE TABLE IF NOT EXISTS schedule_drafts (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    operation VARCHAR(6) NOT NULL CHECK (operation IN ('update', 'backup')),
    firmware VARCHAR(120),
    timing VARCHAR(4) NOT NULL CHECK (timing IN ('once', 'cron')),
    execute_at TIMESTAMPTZ,
    cron VARCHAR(120),
    backup_before BOOLEAN NOT NULL DEFAULT false,
    backup_after BOOLEAN NOT NULL DEFAULT false,
    email VARCHAR(254),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK ((timing = 'once' AND execute_at IS NOT NULL AND cron IS NULL)
        OR (timing = 'cron' AND cron IS NOT NULL AND execute_at IS NULL)),
    CHECK ((operation = 'update' AND firmware IS NOT NULL)
        OR (operation = 'backup' AND firmware IS NULL AND NOT backup_before AND NOT backup_after))
);

CREATE TABLE IF NOT EXISTS schedule_draft_devices (
    schedule_id BIGINT NOT NULL REFERENCES schedule_drafts(id) ON DELETE CASCADE,
    device_id BIGINT NOT NULL REFERENCES devices(id),
    PRIMARY KEY (schedule_id, device_id)
);

CREATE TABLE IF NOT EXISTS schedule_draft_tenants (
    schedule_id BIGINT NOT NULL REFERENCES schedule_drafts(id) ON DELETE CASCADE,
    tenant_id BIGINT NOT NULL REFERENCES tenants(id),
    PRIMARY KEY (schedule_id, tenant_id)
);

CREATE TABLE IF NOT EXISTS schedule_draft_collections (
    schedule_id BIGINT NOT NULL REFERENCES schedule_drafts(id) ON DELETE CASCADE,
    collection_id BIGINT NOT NULL REFERENCES collections(id),
    PRIMARY KEY (schedule_id, collection_id)
);

COMMIT;
