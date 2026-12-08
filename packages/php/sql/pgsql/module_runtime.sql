CREATE TABLE IF NOT EXISTS flowdesk_module_action_audit (
  id bigserial PRIMARY KEY,
  module_key varchar(160) NOT NULL,
  action_key varchar(120) NOT NULL,
  operation_key varchar(160) NOT NULL,
  result varchar(24) NOT NULL,
  operator_key varchar(160) NOT NULL DEFAULT '',
  request_id varchar(160) NOT NULL DEFAULT '',
  detail_json text,
  created_at timestamp without time zone
);

CREATE INDEX IF NOT EXISTS idx_module_action_audit
  ON flowdesk_module_action_audit (module_key, action_key, created_at);

CREATE INDEX IF NOT EXISTS idx_module_action_operator
  ON flowdesk_module_action_audit (operator_key, created_at);

CREATE TABLE IF NOT EXISTS flowdesk_module_action_idempotency (
  id bigserial PRIMARY KEY,
  scope_key varchar(191) NOT NULL,
  request_key varchar(191) NOT NULL,
  status varchar(24) NOT NULL DEFAULT 'processing',
  result_json text,
  created_at timestamp without time zone,
  updated_at timestamp without time zone,
  CONSTRAINT uk_module_action_request UNIQUE (scope_key, request_key)
);

CREATE INDEX IF NOT EXISTS idx_module_action_status
  ON flowdesk_module_action_idempotency (status, updated_at);
