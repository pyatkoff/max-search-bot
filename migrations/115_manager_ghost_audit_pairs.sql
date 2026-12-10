CREATE TABLE IF NOT EXISTS manager_ghost_audit_pairs (
    message_id BIGINT UNSIGNED NOT NULL,
    job_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    disposition VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    context_json MEDIUMTEXT NOT NULL,
    sol_draft TEXT NOT NULL,
    manager_reply MEDIUMTEXT NOT NULL,
    saved_at DATETIME NOT NULL,
    PRIMARY KEY (message_id),
    UNIQUE KEY manager_ghost_audit_job (job_id),
    KEY manager_ghost_audit_saved (saved_at, message_id),
    CONSTRAINT manager_ghost_audit_message_fk FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS manager_ghost_sol_metrics (
    job_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_started_ms BIGINT UNSIGNED NOT NULL,
    recorded_ms BIGINT UNSIGNED NULL,
    webhook_ms BIGINT UNSIGNED NULL,
    ready_observed_ms BIGINT UNSIGNED NULL,
    ttfb_ms INT UNSIGNED NULL,
    total_ms INT UNSIGNED NULL,
    input_tokens INT UNSIGNED NULL,
    cached_tokens INT UNSIGNED NULL,
    fallback_attempted TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (job_id),
    KEY manager_ghost_sol_metrics_started (request_started_ms),
    CONSTRAINT manager_ghost_sol_metrics_job_fk FOREIGN KEY (job_id) REFERENCES manager_prepared_replies(job_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
