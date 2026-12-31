ALTER TABLE idempotency_requests ADD COLUMN legacy_ci TINYINT NOT NULL DEFAULT 1,
 MODIFY COLUMN request_key VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 ADD INDEX legacy_owner (owner,legacy_ci);
