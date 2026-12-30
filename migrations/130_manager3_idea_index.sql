-- Replaceable scheduling data, not a forecast observation or authority to contact.
-- No text, contact details, quoted prices, or personal deferrals.
CREATE TABLE IF NOT EXISTS manager3_idea_index (
    conversation_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    version_id INT UNSIGNED NOT NULL,
    scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    event_id BIGINT UNSIGNED NOT NULL,
    profile_id BIGINT UNSIGNED NOT NULL,
    evaluated_unix BIGINT UNSIGNED NOT NULL,
    next_check_unix BIGINT UNSIGNED NOT NULL,
    priority_band TINYINT UNSIGNED NOT NULL,
    expected_rub INT UNSIGNED NULL,
    CONSTRAINT fk_m3_idea_index_conversation FOREIGN KEY (conversation_id)
        REFERENCES conversations(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
