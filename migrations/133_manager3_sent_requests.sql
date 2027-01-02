-- A separate immutable pair for each recorded delivery, never per-dialogue upserts.
-- No chat text, external identifiers, network locations or page bodies.
CREATE TABLE IF NOT EXISTS manager3_sent_requests (
    message_id BIGINT UNSIGNED NOT NULL,
    customer_message_id BIGINT UNSIGNED NULL,
    sent_at_unix BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_state VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    option_state VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    snapshot_json MEDIUMTEXT NOT NULL,
    snapshot_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (message_id),
    KEY sent_window (sent_at_unix),
    CONSTRAINT m3_sent_message_fk FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    CONSTRAINT m3_sent_request_fk FOREIGN KEY (customer_message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
