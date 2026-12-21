-- One selection for the AnyTour archive, independent of chat routing and shifts.
CREATE TABLE IF NOT EXISTS manager_ghost_review_team (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    reviewer_1 BIGINT UNSIGNED NULL,
    reviewer_2 BIGINT UNSIGNED NULL,
    reviewer_3 BIGINT UNSIGNED NULL,
    reviewer_4 BIGINT UNSIGNED NULL,
    selection_kind VARCHAR(12) NOT NULL DEFAULT 'pending',
    changed_by BIGINT UNSIGNED NULL,
    changed_at DATETIME NULL,
    setup_key VARCHAR(128) NULL,
    setup_until DATETIME NULL,
    setup_sha CHAR(40) NULL,
    CONSTRAINT fk_ghost_team_1 FOREIGN KEY (reviewer_1) REFERENCES managers(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_ghost_team_2 FOREIGN KEY (reviewer_2) REFERENCES managers(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_ghost_team_3 FOREIGN KEY (reviewer_3) REFERENCES managers(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_ghost_team_4 FOREIGN KEY (reviewer_4) REFERENCES managers(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_ghost_team_editor FOREIGN KEY (changed_by) REFERENCES managers(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

INSERT INTO manager_ghost_review_team (id)
SELECT 1 WHERE NOT EXISTS (SELECT 1 FROM manager_ghost_review_team WHERE id=1);
