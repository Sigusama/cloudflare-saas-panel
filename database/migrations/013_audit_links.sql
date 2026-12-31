CREATE TABLE IF NOT EXISTS audit_links (
    audit_id BIGINT UNSIGNED NOT NULL,
    member_no INT UNSIGNED NOT NULL,
    operation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    domain_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    job_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    hostname VARCHAR(253) NOT NULL DEFAULT '',
    PRIMARY KEY (audit_id, member_no, job_id),
    KEY audit_operation (operation_id, audit_id),
    KEY audit_domain (domain_id, audit_id),
    KEY audit_job (job_id, audit_id),
    FOREIGN KEY (audit_id) REFERENCES audit_logs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
