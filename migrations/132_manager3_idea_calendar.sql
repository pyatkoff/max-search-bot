-- Replaceable review schedule only. No CRM deadlines, viewer state or message text.
SET @m3_reason_column=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager3_idea_index' AND COLUMN_NAME='review_reason');
SET @m3_reason_sql=IF(@m3_reason_column=0,'ALTER TABLE manager3_idea_index ADD COLUMN review_reason VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL','DO 0');
PREPARE m3_reason_migration FROM @m3_reason_sql;
EXECUTE m3_reason_migration;
DEALLOCATE PREPARE m3_reason_migration;

SET @m3_review_unix_column=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager3_idea_index' AND COLUMN_NAME='review_unix');
SET @m3_review_unix_sql=IF(@m3_review_unix_column=0,'ALTER TABLE manager3_idea_index ADD COLUMN review_unix BIGINT UNSIGNED NULL','DO 0');
PREPARE m3_review_unix_migration FROM @m3_review_unix_sql;
EXECUTE m3_review_unix_migration;
DEALLOCATE PREPARE m3_review_unix_migration;
