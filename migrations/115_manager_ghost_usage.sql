-- Private Manager2 interaction times only. Event rows follow the prepared job lifetime.
CREATE TABLE IF NOT EXISTS manager_ghost_usage (
    job_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    manager_id BIGINT UNSIGNED NOT NULL,
    shown_at DATETIME NULL,
    accepted_at DATETIME NULL,
    edited_at DATETIME NULL,
    PRIMARY KEY (job_id,manager_id),
    KEY manager_ghost_usage_shown (shown_at),
    CONSTRAINT fk_manager_ghost_usage_job FOREIGN KEY (job_id)
        REFERENCES manager_prepared_replies (job_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
