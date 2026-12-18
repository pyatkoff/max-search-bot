<?php
declare(strict_types=1);
// Only loaded by the temporary loopback server in run_channel_post_entry_regression.php.
if (PHP_SAPI !== 'cli-server' || !defined('CPE_MAX2_TEST')) { http_response_code(404); exit; }
require_once __DIR__.'/channel_post_entry_fixture.php';
[$db, , $posts] = createChannelPostEntryFixture();
$root = dirname(__DIR__, 2);
$map = json_decode(file_get_contents($root.'/resources/max2-common-v2/canonical-map-v1055.json'), true, 16, JSON_THROW_ON_ERROR);
$pair = array_values($map['bindings_by_post_id'])[0];
$scenario = $_GET['case'] ?? '';
$actor = 98779589;
$payload = 'p_'.str_repeat('aB-_', 6);
$tag = str_repeat('ac01b9', 5);
$digest = hash('sha256','anytour/max2/bind/v1|'.$tag);
$traffic = TrafficAttributionService::file($root, -$actor);
if (file_exists($traffic)) throw new RuntimeException('fixture_traffic_exists');
register_shutdown_function(static function() use ($traffic) { if (is_file($traffic)) unlink($traffic); });
$db->exec('ALTER TABLE conversations ADD COLUMN is_test INTEGER NOT NULL DEFAULT 0');
$db->prepare("UPDATE post_channels SET channel_id=? WHERE platform='max'")->execute([$map['channel_id']]);
$db->prepare('UPDATE post_publications SET id=?,start_payload=? WHERE id=?')
    ->execute([$pair['publication_id'],$payload,$posts['max']['publication_id']]);
$db->prepare('UPDATE post_versions SET snapshot_json=? WHERE publication_id=?')
    ->execute([json_encode(['post_url'=>$scenario === 'wrong_post' ? 'https://example.invalid' : $pair['post_url']]), $pair['publication_id']]);
$db->exec("INSERT INTO customers(id,display_name) VALUES(1,'Fixture')");
$db->prepare("INSERT INTO customer_channels(id,customer_id,project_key,channel,external_user_id,external_chat_id)
    VALUES(1,1,'anytour','max',?,?)")->execute([(string)($actor + (int)($scenario === 'wrong_actor')),(string)-$actor]);
$db->prepare("INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,external_chat_id,status,manager_id)
    VALUES(1,1,1,'anytour',1,'max',?,'manager',3)")->execute([(string)-$actor]);

if ($scenario !== 'absent') {
    $ddl = file_get_contents($root.'/migrations/117_max2_hotel_entry_receipts.sql');
    $ddl = str_replace([' CHARACTER SET ascii COLLATE ascii_bin', ' UNSIGNED', ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'], ['', '', ');'], $ddl);
    $ddl = preg_replace('/^\s*KEY [a-z0-9_]+ \([^\n]+\),\n/m', '', $ddl);
    $ddl = preg_replace('/UNIQUE KEY [a-z0-9_]+/', 'UNIQUE', $ddl);
    $db->exec($ddl);
}
if ($scenario === 'already_used') {
    $db->exec("INSERT INTO post_entries(id,conversation_id,entry_key) VALUES(91,1,'prior')");
    $db->prepare('INSERT INTO max2_hotel_entry_receipts_v1 VALUES(91,1,?,1)')->execute([$digest]);
}
define('MAX_SEARCH_WEBHOOK_SECRET','fixture-max-secret');
$update = json_decode(file_get_contents('php://input'),true);
$before = time();
ob_start();
MaxUpdateHandler::handle();
$reply = ob_get_clean();
$row = $db->query("SELECT * FROM post_entries WHERE entry_key<>'prior'")->fetch(PDO::FETCH_ASSOC);
$receipts = $scenario === 'absent' ? [] : $db->query('SELECT * FROM max2_hotel_entry_receipts_v1')->fetchAll(PDO::FETCH_ASSOC);
$r = $receipts[0] ?? null;
$meta = is_file($traffic) ? json_decode(file_get_contents($traffic),true) : [];
$journal = $db->query('SELECT * FROM conversation_events')->fetchAll(PDO::FETCH_ASSOC);
$messages = $db->query('SELECT * FROM messages')->fetchAll(PDO::FETCH_ASSOC);
$tracked = ($meta['raw'] ?? '') === $payload && (MaxSearchApi::$funnel[0]['payload']['payload'] ?? '') === $payload;
$private = !str_contains(json_encode([$receipts,$meta,$journal,$messages,MaxSearchApi::$funnel]),$tag);
$unchanged = $reply === 'ok' && $private && !$messages && !MaxSearchApi::$goals && !MaxSearchApi::$greetings
    && (int)$db->query("SELECT COUNT(*) FROM conversations WHERE id=1 AND status='manager' AND manager_id=3 AND source_id=1")->fetchColumn() === 1;
$canonical = $tracked && $row && $row['entry_key'] === hash('sha256','max|'.$map['post_bot_key'].'|'.ChannelPostEntryService::eventKey('max',$update));
echo json_encode([
    'safe'=>$unchanged, 'canonical'=>$canonical, 'rejected'=>!$row && !$meta && !$journal && !MaxSearchApi::$funnel,
    'new'=>$r && count($receipts)===1 && $row && $r['entry_id']===$row['id'] && $r['conversation_id']===1
        && $r['tag_sha256']===$digest && $r['observed_at_unix']>=$before && $r['observed_at_unix']<=time(),
    'none'=>!$receipts,
    'unchanged'=>$r && count($receipts)===1 && $r['entry_id']===91 && $r['observed_at_unix']===1 && $r['tag_sha256']===$digest,
]);
