-- DeckCore standalone & Hub-Spoke RBAC policy tables (PostgreSQL 11+ compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS "flowdesk_role_policy" (
    "id" BIGSERIAL PRIMARY KEY,
    "node_key" VARCHAR(64) NOT NULL DEFAULT 'default',
    "role_key" VARCHAR(64) NOT NULL,
    "role_name" VARCHAR(120) NOT NULL DEFAULT '',
    "description" VARCHAR(255) NOT NULL DEFAULT '',
    "permissions_json" TEXT,
    "status" SMALLINT NOT NULL DEFAULT 1,
    "revision" INTEGER NOT NULL DEFAULT 1,
    "updated_by" VARCHAR(120) NOT NULL DEFAULT '',
    "crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "uptime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT "uniq_flowdesk_role_node_key" UNIQUE ("node_key", "role_key")
);

CREATE INDEX IF NOT EXISTS "idx_flowdesk_role_status" ON "flowdesk_role_policy" ("node_key", "status");

CREATE TABLE IF NOT EXISTS "flowdesk_subject_access" (
    "id" BIGSERIAL PRIMARY KEY,
    "node_key" VARCHAR(64) NOT NULL DEFAULT 'default',
    "subject_key" VARCHAR(120) NOT NULL,
    "auth_mode" VARCHAR(32) NOT NULL DEFAULT 'flowdesk',
    "roles_json" TEXT,
    "extra_grants_json" TEXT,
    "extra_denies_json" TEXT,
    "data_scope_json" TEXT,
    "policy_revision" INTEGER NOT NULL DEFAULT 1,
    "updated_by" VARCHAR(120) NOT NULL DEFAULT '',
    "crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "uptime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT "uniq_flowdesk_subject_node" UNIQUE ("node_key", "subject_key")
);

CREATE INDEX IF NOT EXISTS "idx_flowdesk_subject_mode" ON "flowdesk_subject_access" ("node_key", "auth_mode");
