-- One bounded, redacted projection per chat. No raw metadata, capability links or provider calls.
CREATE TABLE IF NOT EXISTS manager_ghost_history (
    conversation_id BIGINT UNSIGNED NOT NULL,
    latest_message_id BIGINT UNSIGNED NOT NULL,
    version SMALLINT UNSIGNED NOT NULL,
    payload MEDIUMBLOB NOT NULL,
    payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (conversation_id),
    CONSTRAINT manager_ghost_history_conversation_fk FOREIGN KEY (conversation_id)
        REFERENCES conversations(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
