-- Only the current private explanation. Original grades and comments remain with their owners.
CREATE TABLE IF NOT EXISTS manager_ghost_analyses (
    job_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    case_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    analysis_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    verdict VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    explanation TEXT NOT NULL,
    advice TEXT NOT NULL,
    analyzed_at DATETIME NOT NULL,
    PRIMARY KEY (job_id, case_revision),
    CONSTRAINT fk_ghost_analysis_grade FOREIGN KEY (job_id, case_revision)
        REFERENCES manager_ghost_astra_reviews(job_id, case_revision) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
