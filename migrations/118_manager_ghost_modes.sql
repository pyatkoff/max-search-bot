-- One decision per automatic draft. No history is guessed from later UI activity.
CREATE TABLE IF NOT EXISTS manager_ghost_modes (
    job_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    decided_ms BIGINT UNSIGNED NOT NULL,
    focus_cabinet VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    requested_tier VARCHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    served_tier VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL,
    result_kind VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    output_tokens INT UNSIGNED NULL,
    PRIMARY KEY (job_id),
    CONSTRAINT manager_ghost_modes_job_fk FOREIGN KEY (job_id) REFERENCES manager_prepared_replies(job_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
