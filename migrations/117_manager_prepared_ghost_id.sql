-- Atomic generated receipt for usable automatic replies. Never backfill legacy history.
SET @ghost_id_column=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager_prepared_replies' AND COLUMN_NAME='ghost_id');
SET @ghost_id_sql=IF(@ghost_id_column=0,
    'ALTER TABLE manager_prepared_replies ADD COLUMN ghost_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL','DO 0');
PREPARE ghost_id_migration FROM @ghost_id_sql;
EXECUTE ghost_id_migration;
DEALLOCATE PREPARE ghost_id_migration;
