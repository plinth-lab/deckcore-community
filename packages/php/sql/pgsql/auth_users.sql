-- DeckCore standalone & SSO account directory (PostgreSQL 11+ compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS "flowdesk_user" (
    "id" BIGSERIAL PRIMARY KEY,
    "username" VARCHAR(120) NOT NULL,
    "nickname" VARCHAR(120) NOT NULL DEFAULT '',
    "email" VARCHAR(191) NOT NULL DEFAULT '',
    "password_hash" VARCHAR(255) NOT NULL DEFAULT '',
    "status" SMALLINT NOT NULL DEFAULT 1,
    "roles_json" TEXT,
    "external_provider" VARCHAR(64) NOT NULL DEFAULT '',
    "external_subject" VARCHAR(191) NOT NULL DEFAULT '',
    "meta_json" TEXT,
    "last_login_at" TIMESTAMP NULL DEFAULT NULL,
    "crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "uptime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT "uniq_flowdesk_user_username" UNIQUE ("username")
);

CREATE INDEX IF NOT EXISTS "idx_flowdesk_user_external" ON "flowdesk_user" ("external_provider", "external_subject");
CREATE INDEX IF NOT EXISTS "idx_flowdesk_user_status" ON "flowdesk_user" ("status");
