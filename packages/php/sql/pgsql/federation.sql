CREATE TABLE IF NOT EXISTS "flowdesk_federation_node" (
    "id" BIGSERIAL PRIMARY KEY,
    "node_key" VARCHAR(64) COLLATE "C" NOT NULL,
    "node_name" VARCHAR(120) NOT NULL DEFAULT '',
    "base_url" VARCHAR(255) NOT NULL,
    "shared_secret" VARCHAR(255) NOT NULL DEFAULT '',
    "catalog_hash" VARCHAR(64) NOT NULL DEFAULT '',
    "catalog_json" TEXT NULL,
    "status" SMALLINT NOT NULL DEFAULT 1,
    "health_status" VARCHAR(24) NOT NULL DEFAULT 'unknown',
    "last_heartbeat_at" TIMESTAMP NULL,
    "revision" INT NOT NULL DEFAULT 1,
    "updated_by" VARCHAR(120) NOT NULL DEFAULT '',
    "crtime" TIMESTAMP NULL,
    "uptime" TIMESTAMP NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS "uk_fd_fed_node" ON "flowdesk_federation_node" ("node_key");
CREATE INDEX IF NOT EXISTS "idx_fd_fed_status" ON "flowdesk_federation_node" ("status");
CREATE INDEX IF NOT EXISTS "idx_fd_fed_health" ON "flowdesk_federation_node" ("health_status");
