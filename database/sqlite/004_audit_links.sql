CREATE TABLE IF NOT EXISTS audit_links (
    audit_id INTEGER NOT NULL REFERENCES audit_logs(id) ON DELETE CASCADE,
    member_no INTEGER NOT NULL,
    operation_id INTEGER NOT NULL DEFAULT 0,
    domain_id INTEGER NOT NULL DEFAULT 0,
    job_id INTEGER NOT NULL DEFAULT 0,
    hostname TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (audit_id, member_no, job_id)
);
CREATE INDEX IF NOT EXISTS audit_operation ON audit_links(operation_id, audit_id);
CREATE INDEX IF NOT EXISTS audit_domain ON audit_links(domain_id, audit_id);
CREATE INDEX IF NOT EXISTS audit_job ON audit_links(job_id, audit_id);
