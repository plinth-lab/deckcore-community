-- DeckCore standalone & Hub-Spoke RBAC policy tables (SQLite 3 compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS "flowdesk_role_policy" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "node_key" TEXT NOT NULL DEFAULT 'default',
    "role_key" TEXT NOT NULL,
    "role_name" TEXT NOT NULL DEFAULT '',
    "description" TEXT NOT NULL DEFAULT '',
    "permissions_json" TEXT,
    "status" INTEGER NOT NULL DEFAULT 1,
    "revision" INTEGER NOT NULL DEFAULT 1,
    "updated_by" TEXT NOT NULL DEFAULT '',
    "crtime" TEXT NOT NULL,
    "uptime" TEXT NOT NULL,
    UNIQUE ("node_key", "role_key")
);

CREATE INDEX IF NOT EXISTS "idx_flowdesk_role_status" ON "flowdesk_role_policy" ("node_key", "status");

CREATE TABLE IF NOT EXISTS "flowdesk_subject_access" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "node_key" TEXT NOT NULL DEFAULT 'default',
    "subject_key" TEXT NOT NULL,
    "auth_mode" TEXT NOT NULL DEFAULT 'flowdesk',
    "roles_json" TEXT,
    "extra_grants_json" TEXT,
    "extra_denies_json" TEXT,
    "data_scope_json" TEXT,
    "policy_revision" INTEGER NOT NULL DEFAULT 1,
    "updated_by" TEXT NOT NULL DEFAULT '',
    "crtime" TEXT NOT NULL,
    "uptime" TEXT NOT NULL,
    UNIQUE ("node_key", "subject_key")
);

CREATE INDEX IF NOT EXISTS "idx_flowdesk_subject_mode" ON "flowdesk_subject_access" ("node_key", "auth_mode");
