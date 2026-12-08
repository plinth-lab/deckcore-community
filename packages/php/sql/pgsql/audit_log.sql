-- DeckCore global append-only audit log (PostgreSQL 11+ compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS "flowdesk_audit_log" (
    "id" BIGSERIAL PRIMARY KEY,
    "node_key" VARCHAR(64) NOT NULL DEFAULT 'default',
    "category" VARCHAR(64) NOT NULL DEFAULT 'system',
    "action" VARCHAR(96) NOT NULL DEFAULT '',
    "target_type" VARCHAR(64) NOT NULL DEFAULT '',
    "target_id" VARCHAR(120) NOT NULL DEFAULT '',
    "operator_key" VARCHAR(120) NOT NULL DEFAULT '',
    "operator_ip" VARCHAR(64) NOT NULL DEFAULT '',
    "request_id" VARCHAR(64) NOT NULL DEFAULT '',
    "http_method" VARCHAR(16) NOT NULL DEFAULT '',
    "http_path" VARCHAR(255) NOT NULL DEFAULT '',
    "result" VARCHAR(24) NOT NULL DEFAULT 'success',
    "summary" VARCHAR(255) NOT NULL DEFAULT '',
    "before_json" TEXT,
    "after_json" TEXT,
    "diff_json" TEXT,
    "meta_json" TEXT,
    "crtime" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_fd_audit_node_time" ON "flowdesk_audit_log" ("node_key", "crtime");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_operator" ON "flowdesk_audit_log" ("node_key", "operator_key", "crtime");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_target" ON "flowdesk_audit_log" ("node_key", "target_type", "target_id");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_cat_act" ON "flowdesk_audit_log" ("node_key", "category", "action");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_req" ON "flowdesk_audit_log" ("request_id");
