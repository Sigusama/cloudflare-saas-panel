-- SPDX-License-Identifier: AGPL-3.0-only
-- Initial SQLite schema corresponding to MySQL migrations 001 through 009.

CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT COLLATE NOCASE NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE settings (
    name TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    provider TEXT NOT NULL DEFAULT 'cloudflare',
    token_encrypted TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    checked_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    deleted_at TEXT NULL,
    auth_type TEXT NOT NULL DEFAULT 'api_token'
);

CREATE TABLE zones (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL,
    cf_id TEXT NOT NULL,
    name TEXT NOT NULL,
    status TEXT NOT NULL,
    UNIQUE (account_id,cf_id),
    FOREIGN KEY (account_id) REFERENCES accounts(id)
);

CREATE TABLE profiles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    account_id INTEGER NOT NULL,
    zone_id TEXT NOT NULL,
    zone_name TEXT NOT NULL,
    cname_target TEXT NOT NULL,
    fallback_origin TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    deleted_at TEXT NULL,
    FOREIGN KEY (account_id) REFERENCES accounts(id)
);

CREATE TABLE entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    kind TEXT NOT NULL,
    targets TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    deleted_at TEXT NULL,
    zone_ref INTEGER NULL,
    hostname TEXT NULL UNIQUE
);

CREATE TABLE origins (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    profile_id INTEGER NOT NULL,
    mode TEXT NOT NULL,
    hostname TEXT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    deleted_at TEXT NULL,
    source_ip TEXT NULL,
    source_hostname TEXT NULL,
    external_dns_json TEXT NULL,
    FOREIGN KEY (profile_id) REFERENCES profiles(id)
);

CREATE TABLE domains (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    hostname TEXT NOT NULL UNIQUE,
    profile_id INTEGER NOT NULL,
    dns_account_id INTEGER NOT NULL,
    dns_zone_id TEXT NOT NULL,
    entry_id INTEGER NOT NULL,
    origin_id INTEGER NOT NULL,
    replace_existing INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'queued',
    cf_hostname_id TEXT NULL,
    hostname_created INTEGER NOT NULL DEFAULT 0,
    hostname_status TEXT NOT NULL DEFAULT 'pending',
    ssl_status TEXT NOT NULL DEFAULT 'pending',
    cleanup_status TEXT NOT NULL DEFAULT 'pending',
    remote_json TEXT NULL,
    diagnostic_json TEXT NULL,
    last_error TEXT NULL,
    next_check_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    applied_config TEXT NULL,
    config_version INTEGER NOT NULL DEFAULT 1,
    deleted_at TEXT NULL,
    adopted INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (profile_id) REFERENCES profiles(id),
    FOREIGN KEY (dns_account_id) REFERENCES accounts(id),
    FOREIGN KEY (entry_id) REFERENCES entries(id),
    FOREIGN KEY (origin_id) REFERENCES origins(id)
);

CREATE TABLE jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL,
    kind TEXT NOT NULL DEFAULT 'onboard',
    stage TEXT NOT NULL DEFAULT 'precheck',
    status TEXT NOT NULL DEFAULT 'queued',
    attempts INTEGER NOT NULL DEFAULT 0,
    checks INTEGER NOT NULL DEFAULT 0,
    context_json TEXT NULL,
    last_error TEXT NULL,
    run_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (domain_id) REFERENCES domains(id)
);

CREATE TABLE verification_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL,
    purpose TEXT NOT NULL,
    name TEXT NOT NULL,
    value TEXT NOT NULL,
    fingerprint TEXT NOT NULL,
    zone_id TEXT NOT NULL,
    record_id TEXT NOT NULL,
    owned INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'present',
    UNIQUE (domain_id,fingerprint),
    FOREIGN KEY (domain_id) REFERENCES domains(id)
);

CREATE TABLE dns_changes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL,
    job_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    zone_id TEXT NOT NULL,
    record_id TEXT NULL,
    action TEXT NOT NULL,
    purpose TEXT NOT NULL,
    before_json TEXT NULL,
    after_json TEXT NULL,
    state TEXT NOT NULL DEFAULT 'planned',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (domain_id) REFERENCES domains(id),
    FOREIGN KEY (job_id) REFERENCES jobs(id)
);

CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor TEXT NOT NULL,
    domain_id INTEGER NULL,
    job_id INTEGER NULL,
    event TEXT NOT NULL,
    message TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE api_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    scopes TEXT NOT NULL,
    expires_at TEXT NULL,
    revoked_at TEXT NULL,
    last_used_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE api_rate_limits (
    bucket TEXT PRIMARY KEY,
    hits INTEGER NOT NULL,
    expires_at TEXT NOT NULL
);

CREATE TABLE idempotency_requests (
    owner TEXT NOT NULL,
    request_key TEXT NOT NULL,
    fingerprint TEXT NOT NULL,
    response_json TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(owner,request_key)
);

CREATE TABLE domain_changes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL,
    job_id INTEGER NULL,
    from_config TEXT NOT NULL,
    to_config TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued',
    remote_before_json TEXT NULL,
    remote_after_json TEXT NULL,
    baseline_dns_json TEXT NULL,
    remote_write_planned INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (domain_id) REFERENCES domains(id),
    FOREIGN KEY (job_id) REFERENCES jobs(id)
);

CREATE TABLE managed_sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    zone_id TEXT NOT NULL,
    hostname TEXT NOT NULL,
    source_ip TEXT NULL,
    record_id TEXT NULL,
    state TEXT NOT NULL DEFAULT 'planned',
    after_json TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    source_hostname TEXT NULL,
    UNIQUE (domain_id,hostname),
    FOREIGN KEY (domain_id) REFERENCES domains(id),
    FOREIGN KEY (account_id) REFERENCES accounts(id)
);

CREATE TABLE entry_routes (
    entry_id INTEGER PRIMARY KEY,
    account_id INTEGER NOT NULL,
    zone_id TEXT NOT NULL,
    hostname TEXT NOT NULL UNIQUE,
    desired_json TEXT NOT NULL,
    records_json TEXT NULL,
    state TEXT NOT NULL DEFAULT 'planned',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (entry_id) REFERENCES entries(id),
    FOREIGN KEY (account_id) REFERENCES accounts(id)
);

CREATE TABLE discovery_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    state TEXT NOT NULL DEFAULT 'reading',
    demo INTEGER NOT NULL DEFAULT 0,
    cursor_json TEXT NOT NULL,
    steps INTEGER NOT NULL DEFAULT 0,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE discovery_zones (
    run_id INTEGER NOT NULL,
    position INTEGER NOT NULL,
    zone_ref INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    account_name TEXT NOT NULL,
    zone_id TEXT NOT NULL,
    zone_name TEXT NOT NULL,
    read_saas INTEGER NOT NULL DEFAULT 1,
    dns_status TEXT NOT NULL DEFAULT 'pending',
    fallback_status TEXT NOT NULL DEFAULT 'pending',
    hostnames_status TEXT NOT NULL DEFAULT 'pending',
    dns_json TEXT NOT NULL,
    fallback_json TEXT NULL,
    hostnames_json TEXT NOT NULL,
    errors_json TEXT NOT NULL,
    PRIMARY KEY(run_id,position),
    UNIQUE (run_id,zone_ref),
    FOREIGN KEY(run_id) REFERENCES discovery_runs(id) ON DELETE CASCADE
);

CREATE TABLE discovery_items (
    run_id INTEGER NOT NULL,
    item_key TEXT NOT NULL,
    hostname TEXT NOT NULL,
    account_id INTEGER NOT NULL,
    zone_ref INTEGER NOT NULL,
    payload_json TEXT NOT NULL,
    PRIMARY KEY(run_id,item_key),
    FOREIGN KEY(run_id) REFERENCES discovery_runs(id) ON DELETE CASCADE
);

CREATE TABLE zone_dns_snapshots (
    zone_ref INTEGER PRIMARY KEY,
    records_json TEXT NOT NULL,
    synced_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (zone_ref) REFERENCES zones(id)
);

CREATE TABLE dns_operations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    zone_ref INTEGER NOT NULL,
    record_id TEXT NOT NULL,
    hostname TEXT NOT NULL,
    action TEXT NOT NULL,
    actor TEXT NOT NULL,
    before_json TEXT NOT NULL,
    after_json TEXT NULL,
    options_json TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued',
    write_planned INTEGER NOT NULL DEFAULT 0,
    domain_id INTEGER NULL,
    job_id INTEGER NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    run_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (zone_ref) REFERENCES zones(id)
);

CREATE INDEX jobs_runnable ON jobs(status,run_at);
CREATE INDEX audit_logs_domain_logs ON audit_logs(domain_id,id);
CREATE INDEX audit_logs_job_logs ON audit_logs(job_id,id);
CREATE INDEX domain_changes_change_history ON domain_changes(domain_id,id);
CREATE INDEX discovery_items_hostnames ON discovery_items(run_id,hostname);
CREATE INDEX dns_operations_pending ON dns_operations(status,run_at);
CREATE INDEX dns_operations_zone_record ON dns_operations(zone_ref,record_id,id);

CREATE TRIGGER domains_touch AFTER UPDATE ON domains
FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at AND NEW.updated_at IS NOT CURRENT_TIMESTAMP
BEGIN
    UPDATE domains SET updated_at=CURRENT_TIMESTAMP WHERE id=NEW.id;
END;

CREATE TRIGGER jobs_touch AFTER UPDATE ON jobs
FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at AND NEW.updated_at IS NOT CURRENT_TIMESTAMP
BEGIN
    UPDATE jobs SET updated_at=CURRENT_TIMESTAMP WHERE id=NEW.id;
END;

CREATE TRIGGER domain_changes_touch AFTER UPDATE ON domain_changes
FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at AND NEW.updated_at IS NOT CURRENT_TIMESTAMP
BEGIN
    UPDATE domain_changes SET updated_at=CURRENT_TIMESTAMP WHERE id=NEW.id;
END;

CREATE TRIGGER discovery_runs_touch AFTER UPDATE ON discovery_runs
FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at AND NEW.updated_at IS NOT CURRENT_TIMESTAMP
BEGIN
    UPDATE discovery_runs SET updated_at=CURRENT_TIMESTAMP WHERE id=NEW.id;
END;

CREATE TRIGGER dns_operations_touch AFTER UPDATE ON dns_operations
FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at AND NEW.updated_at IS NOT CURRENT_TIMESTAMP
BEGIN
    UPDATE dns_operations SET updated_at=CURRENT_TIMESTAMP WHERE id=NEW.id;
END;
