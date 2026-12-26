-- One claim per Manager3 turn revision. A null reason reserves the turn.
CREATE TABLE IF NOT EXISTS manager3_sol_turns (
    revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    input_message_id BIGINT UNSIGNED NOT NULL,
    claimed_at_unix BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (revision),
    KEY idx_manager3_sol_input (conversation_id, input_message_id),
    KEY idx_manager3_sol_claim (claimed_at_unix),
    CONSTRAINT ck_manager3_sol_revision CHECK (CHAR_LENGTH(revision) = 64),
    CONSTRAINT ck_manager3_sol_reason CHECK (reason IS NULL OR CAST(reason AS BINARY) IN ('support','booking','reply','resolved','unclear')),
    CONSTRAINT fk_manager3_sol_input FOREIGN KEY (input_message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
