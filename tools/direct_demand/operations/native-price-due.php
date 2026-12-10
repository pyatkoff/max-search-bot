<?php
declare(strict_types=1);
const NATIVE_DB='/var/www/anytoour/data/www/anytoour.ru/data/db-v1.php';
const TIMER_DIR='/var/www/anytoour/data/hotel-price-monitor';
if (PHP_SAPI!=='cli'||realpath(NATIVE_DB)!==NATIVE_DB) throw new RuntimeException('unexpected_native_db');
require NATIVE_DB;
$db=v2_data_db();
$db->exec('START TRANSACTION READ ONLY');
try {
    $query="SELECT UNIX_TIMESTAMP(NOW()) AS db_now, UNIX_TIMESTAMP(MAX(finished_at)) AS last_finish
        FROM tour_matrix_collection_attempts
        WHERE status IN ('success','empty','timeout') AND criterion='hotel_batch'
          AND target_key LIKE 'monthly:%' AND started_at >= DATE_SUB(NOW(),INTERVAL 7 HOUR)
          AND finished_at <= NOW()";
    $row=$db->query($query)->fetch(PDO::FETCH_ASSOC);
} finally {$db->exec('ROLLBACK');}
$due=$row['last_finish']===null?(int)$row['db_now']:(int)$row['last_finish']+65*60+1;
$slot=(int)(ceil(max($due,time()+20)/900)*900);
$read=static function(string $name):array {
    $path=TIMER_DIR.'/'.$name.'.json';
    if (realpath($path)!==$path || !is_readable($path)) return [];
    $raw=file_get_contents($path,false,null,0,500000);
    $a=json_decode($raw,true);
    return is_array($a)?array_intersect_key($a,array_fill_keys(['state','started_at','finished_at','exit'],true)):[];
};
echo json_encode(['read_at'=>gmdate('c'),'latest_monthly_finish'=>$row['last_finish']===null?null:gmdate('c',(int)$row['last_finish']),
    'earliest_due'=>gmdate('c',$due),'next_native_slot'=>gmdate('c',$slot),
    'last_collection'=>$read('last-collection'),'last_check'=>$read('last-check'),
    'provider_writes'=>0,'route_writes'=>0,'feeds_written'=>0],JSON_THROW_ON_ERROR)."\n";
