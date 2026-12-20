<?php
declare(strict_types=1);
// Only the isolated in-memory test database created by the surrounding fixtures.
if (PHP_SAPI!=='cli') exit(1);
function ledgerMemorySchema(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite') throw new RuntimeException('SYNTHETIC_SQLITE_REQUIRED');
    foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
        if (($database['file']??null)!=='') throw new RuntimeException('SYNTHETIC_MEMORY_REQUIRED');
    }
    $sql=file_get_contents(dirname(__DIR__).'/migrations/112_max2_common_value_v2.sql');
    // Only the dialect differs; use the actual forward migration's constraints.
    $sql=preg_replace('/BIGINT UNSIGNED NOT NULL AUTO_INCREMENT/','INTEGER PRIMARY KEY AUTOINCREMENT',$sql,-1,$auto);
    $sql=str_replace(' CHARACTER SET ascii COLLATE ascii_bin','',$sql);
    $sql=preg_replace('/^\s*PRIMARY KEY \(id\),\n/m','',$sql);
    $sql=preg_replace('/UNIQUE KEY ([a-z0-9_]+) \(/','CONSTRAINT $1 UNIQUE (',$sql);
    $sql=preg_replace('/^\s*KEY ix_m2_common_delivery \(delivery_state,id\),\n/m','',$sql);
    $sql=preg_replace('/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;/',' );',$sql);
    if ($auto!==2||!is_string($sql)) throw new RuntimeException('SYNTHETIC_SCHEMA_TRANSLATION_FAILED');
    $pdo->exec($sql);
}
