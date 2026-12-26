-- One personal decision per dialogue. Keep the revision even after restore or expiry.
CREATE TABLE IF NOT EXISTS manager3_idea_deferrals (
    manager_id BIGINT UNSIGNED NOT NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    question_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    until_utc BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (manager_id, conversation_id),
    CONSTRAINT fk_m3_deferral_manager FOREIGN KEY (manager_id)
        REFERENCES managers(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_m3_deferral_conversation FOREIGN KEY (conversation_id)
        REFERENCES conversations(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
