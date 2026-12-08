-- DeckCore standalone & SSO account directory (SQLite 3 compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS "flowdesk_user" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "username" TEXT NOT NULL UNIQUE,
    "nickname" TEXT NOT NULL DEFAULT '',
    "email" TEXT NOT NULL DEFAULT '',
    "password_hash" TEXT NOT NULL DEFAULT '',
    "status" INTEGER NOT NULL DEFAULT 1,
    "roles_json" TEXT,
    "external_provider" TEXT NOT NULL DEFAULT '',
    "external_subject" TEXT NOT NULL DEFAULT '',
    "meta_json" TEXT,
    "last_login_at" TEXT NULL DEFAULT NULL,
    "crtime" TEXT NOT NULL,
    "uptime" TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS "idx_flowdesk_user_external" ON "flowdesk_user" ("external_provider", "external_subject");
CREATE INDEX IF NOT EXISTS "idx_flowdesk_user_status" ON "flowdesk_user" ("status");
