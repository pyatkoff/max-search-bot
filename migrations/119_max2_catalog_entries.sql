-- Only genuine AnyTour MAX bot starts for explicitly admitted catalog hotels.
-- click_digest is an unverified claim until the separate actor-bound lookup succeeds.
CREATE TABLE IF NOT EXISTS max2_catalog_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entry_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    click_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    customer_channel_id BIGINT UNSIGNED NOT NULL,
    external_user_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    offer_id VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_m2_catalog_entry (entry_key),
    UNIQUE KEY uq_m2_catalog_claim (external_user_id, click_digest),
    KEY idx_m2_catalog_history (conversation_id, created_at, id),
    CONSTRAINT ck_m2_catalog_offer CHECK (offer_id IN ('max_228','max_516','max_877','max_1554','max_1654','max_2077','max_3726','max_3737')),
    CONSTRAINT fk_m2_catalog_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
