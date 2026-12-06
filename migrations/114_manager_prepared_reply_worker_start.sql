-- Managers may take queued work. Work already handed out under the previous
-- code is conservatively considered started until its existing expiry.
SET @prepared_started_column=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager_prepared_replies' AND COLUMN_NAME='worker_started_at');
SET @prepared_started_sql=IF(@prepared_started_column=0,'ALTER TABLE manager_prepared_replies ADD COLUMN worker_started_at DATETIME NULL','DO 0');
PREPARE prepared_started_migration FROM @prepared_started_sql;
EXECUTE prepared_started_migration;
DEALLOCATE PREPARE prepared_started_migration;
UPDATE manager_prepared_replies SET worker_started_at=created_at
WHERE @prepared_started_column=0 AND status='pending' AND expires_at>UTC_TIMESTAMP() AND worker_started_at IS NULL;
