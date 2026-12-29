-- Private pre-outcome dialogue observations. The first general estimate must
-- not prevent recording the first individual forecast. Neither is rewritten.
CREATE TABLE IF NOT EXISTS manager3_dialogue_observations (
    conversation_id BIGINT UNSIGNED NOT NULL,
    individual TINYINT UNSIGNED NOT NULL,
    after_offer TINYINT UNSIGNED NOT NULL,
    scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    latest_message_id BIGINT UNSIGNED NOT NULL,
    source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    history_only TINYINT UNSIGNED NOT NULL,
    fit VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    probability_ppm INT UNSIGNED NOT NULL,
    base_rub INT UNSIGNED NOT NULL,
    value_rub INT UNSIGNED NOT NULL,
    observed_unix BIGINT UNSIGNED NOT NULL,
    horizon_unix BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (conversation_id, individual, after_offer),
    CONSTRAINT fk_m3_dialogue_observation_conversation FOREIGN KEY (conversation_id)
        REFERENCES conversations(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Only a scan position. It confers no contact or profile access.
CREATE TABLE IF NOT EXISTS manager3_dialogue_observation_cursor (
    id TINYINT UNSIGNED PRIMARY KEY,
    last_id BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The two passes advance independently. A confirmed trip can appear long
-- after the conversation's first forecast has already been recorded.
INSERT IGNORE INTO manager3_dialogue_observation_cursor (id,last_id) VALUES (1,0),(2,0);
