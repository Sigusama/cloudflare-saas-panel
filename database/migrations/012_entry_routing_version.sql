ALTER TABLE entries ADD COLUMN routing_version BIGINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE entries ADD COLUMN activation_version BIGINT UNSIGNED NOT NULL DEFAULT 1;
UPDATE entries SET routing_version=target_version WHERE routing_version=0;
