-- Personal review preference only. Existing check and defer rows keep a NULL outcome.
SET @m3_review_column=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager3_idea_deferrals' AND COLUMN_NAME='review_outcome');
SET @m3_review_sql=IF(@m3_review_column=0,'ALTER TABLE manager3_idea_deferrals ADD COLUMN review_outcome VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL','DO 0');
PREPARE m3_review_migration FROM @m3_review_sql;
EXECUTE m3_review_migration;
DEALLOCATE PREPARE m3_review_migration;
