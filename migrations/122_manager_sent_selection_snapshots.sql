-- One private, forward-only observation per actual outgoing message.
-- No URL, transcript, provider identity, page body, or advertising value.
CREATE TABLE IF NOT EXISTS manager_sent_selection_snapshots (
    message_id BIGINT UNSIGNED NOT NULL,
    source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    observed_at_unix BIGINT UNSIGNED NOT NULL,
    snapshot_json TEXT NOT NULL,
    snapshot_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (message_id),
    CONSTRAINT manager_sent_selection_message_fk FOREIGN KEY (message_id)
        REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
