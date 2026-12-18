-- Private evidence for one AnyTour MAX hotel entry. No conversion state or customer text.
CREATE TABLE IF NOT EXISTS max2_hotel_entry_receipts_v1 (
    entry_id BIGINT UNSIGNED NOT NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    tag_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    observed_at_unix BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (entry_id),
    UNIQUE KEY uq_max2_hotel_entry_tag (tag_sha256),
    KEY idx_max2_hotel_entry_conversation (conversation_id, observed_at_unix),
    CONSTRAINT fk_max2_hotel_entry FOREIGN KEY (entry_id) REFERENCES post_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
