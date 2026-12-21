-- Private, immutable independent grade. Neither customer text nor reviewer identity is copied.
CREATE TABLE IF NOT EXISTS manager_ghost_astra_reviews (
    job_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    case_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    proposal_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    packet_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    instruction_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    channel VARCHAR(16) NOT NULL,
    model VARCHAR(32) NOT NULL,
    rubric VARCHAR(16) NOT NULL,
    verdict VARCHAR(16) NOT NULL,
    reason VARCHAR(16) NOT NULL,
    graded_at DATETIME NOT NULL,
    PRIMARY KEY (job_id, case_revision),
    CONSTRAINT fk_ghost_astra_job FOREIGN KEY (job_id) REFERENCES manager_prepared_replies(job_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Separate single-use key and last receipt. Do not touch the reviewer roster.
CREATE TABLE IF NOT EXISTS manager_ghost_astra_import (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    setup_key VARCHAR(128) NULL,
    setup_until DATETIME NULL,
    setup_sha CHAR(40) NULL,
    last_batch CHAR(32) NULL,
    last_inserted INT UNSIGNED NOT NULL DEFAULT 0,
    last_duplicates INT UNSIGNED NOT NULL DEFAULT 0,
    last_rejected INT UNSIGNED NOT NULL DEFAULT 0,
    last_conflicts INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

INSERT INTO manager_ghost_astra_import (id)
SELECT 1 WHERE NOT EXISTS (SELECT 1 FROM manager_ghost_astra_import WHERE id=1);
