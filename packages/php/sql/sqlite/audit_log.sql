-- DeckCore global append-only audit log (SQLite 3 compatible)
-- Idempotent migration: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS "flowdesk_audit_log" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "node_key" TEXT NOT NULL DEFAULT 'default',
    "category" TEXT NOT NULL DEFAULT 'system',
    "action" TEXT NOT NULL DEFAULT '',
    "target_type" TEXT NOT NULL DEFAULT '',
    "target_id" TEXT NOT NULL DEFAULT '',
    "operator_key" TEXT NOT NULL DEFAULT '',
    "operator_ip" TEXT NOT NULL DEFAULT '',
    "request_id" TEXT NOT NULL DEFAULT '',
    "http_method" TEXT NOT NULL DEFAULT '',
    "http_path" TEXT NOT NULL DEFAULT '',
    "result" TEXT NOT NULL DEFAULT 'success',
    "summary" TEXT NOT NULL DEFAULT '',
    "before_json" TEXT,
    "after_json" TEXT,
    "diff_json" TEXT,
    "meta_json" TEXT,
    "crtime" TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS "idx_fd_audit_node_time" ON "flowdesk_audit_log" ("node_key", "crtime");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_operator" ON "flowdesk_audit_log" ("node_key", "operator_key", "crtime");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_target" ON "flowdesk_audit_log" ("node_key", "target_type", "target_id");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_cat_act" ON "flowdesk_audit_log" ("node_key", "category", "action");
CREATE INDEX IF NOT EXISTS "idx_fd_audit_req" ON "flowdesk_audit_log" ("request_id");
