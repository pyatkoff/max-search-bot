-- Review the same retained Ghost independently. No extra copy of the input or answer.
CREATE TABLE IF NOT EXISTS manager_ghost_reviews (
    job_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    case_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reviewer_id BIGINT UNSIGNED NOT NULL,
    assigned_at DATETIME NOT NULL,
    participant TINYINT NULL,
    verdict VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reason VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    comment_text TEXT NULL,
    improvement TEXT NULL,
    reviewed_at DATETIME NULL,
    PRIMARY KEY (job_id, reviewer_id),
    KEY idx_ghost_reviewer_queue (reviewer_id, reviewed_at, assigned_at),
    KEY idx_ghost_review_revision (reviewer_id, case_revision),
    CONSTRAINT fk_ghost_review_job FOREIGN KEY (job_id) REFERENCES manager_prepared_replies(job_id) ON DELETE CASCADE,
    CONSTRAINT fk_ghost_review_reviewer FOREIGN KEY (reviewer_id) REFERENCES managers(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
