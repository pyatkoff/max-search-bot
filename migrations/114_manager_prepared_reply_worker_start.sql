-- Managers may take queued work. Work already handed out under the previous
-- code is conservatively considered started until its existing expiry.
SET @prepared_started_column=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager_prepared_replies' AND COLUMN_NAME='worker_started_at');
SET @prepared_started_sql=IF(@prepared_started_column=0,
    'ALTER TABLE manager_prepared_replies ADD COLUMN worker_started_at DATETIME NULL DEFAULT ''2000-01-01 00:00:00''','DO 0');
PREPARE prepared_started_migration FROM @prepared_started_sql;
EXECUTE prepared_started_migration;
DEALLOCATE PREPARE prepared_started_migration;
-- Adding the column marks legacy rows atomically. If deployment is interrupted,
-- a retry still restores the nullable default for future work.
ALTER TABLE manager_prepared_replies ALTER COLUMN worker_started_at SET DEFAULT NULL;
