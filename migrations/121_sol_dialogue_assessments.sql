-- One pre-handoff estimate per recorded input. No transcript, route changes or conversion events.
CREATE TABLE IF NOT EXISTS sol_dialogue_assessments (
    input_message_id BIGINT UNSIGNED NOT NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    recorded_at_unix BIGINT UNSIGNED NOT NULL,
    version TINYINT UNSIGNED NOT NULL,
    purchase_30d_pct TINYINT UNSIGNED NOT NULL,
    priority VARCHAR(16) NOT NULL,
    reason_code VARCHAR(16) NOT NULL,
    PRIMARY KEY (input_message_id),
    KEY idx_sol_dialogue_window (conversation_id, recorded_at_unix, input_message_id),
    CONSTRAINT ck_sol_dialogue_pct CHECK (purchase_30d_pct BETWEEN 0 AND 100),
    CONSTRAINT fk_sol_dialogue_input FOREIGN KEY (input_message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
