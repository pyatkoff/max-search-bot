-- First private, pre-outcome estimate for a confirmed trip. No message bodies or profile JSON.
CREATE TABLE IF NOT EXISTS manager3_forecast_observations (
    conversation_id BIGINT UNSIGNED NOT NULL,
    trip_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    customer_id BIGINT UNSIGNED NOT NULL,
    customer_channel_id BIGINT UNSIGNED NOT NULL,
    channel VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    profile_version INT UNSIGNED NOT NULL,
    profile_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    probability_ppm INT UNSIGNED NOT NULL,
    base_rub INT UNSIGNED NOT NULL,
    value_rub INT UNSIGNED NOT NULL,
    observed_unix BIGINT UNSIGNED NOT NULL,
    horizon_unix BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (conversation_id, trip_id),
    KEY ix_m3_forecast_observed (observed_unix),
    CONSTRAINT fk_m3_forecast_profile FOREIGN KEY (conversation_id, profile_version)
        REFERENCES manager_request_profiles(conversation_id, version) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS manager3_forecast_calibration (
    id TINYINT PRIMARY KEY,
    refreshed_unix BIGINT NOT NULL,
    report_json MEDIUMTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
