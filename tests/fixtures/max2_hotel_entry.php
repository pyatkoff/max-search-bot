<?php
declare(strict_types=1);
// Only loaded by the temporary loopback server in run_channel_post_entry_regression.php.
if (PHP_SAPI !== 'cli-server' || !defined('CPE_MAX2_TEST')) { http_response_code(404); exit; }
require_once __DIR__.'/channel_post_entry_fixture.php';
[$db, , $posts] = createChannelPostEntryFixture();
$root = dirname(__DIR__, 2);
$map = json_decode(file_get_contents($root.'/resources/max2-common-v2/canonical-map-v1055.json'), true, 16, JSON_THROW_ON_ERROR);
$scenario = $_GET['case'] ?? '';
if (str_starts_with($scenario,'supplement')) {
    $map = json_decode(file_get_contents($root.'/resources/max2-common-v2/supplement-v267.json'), true, 16, JSON_THROW_ON_ERROR);
}
$pair = array_values($map['bindings_by_post_id'])[0];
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
    ->execute([json_encode(['post_url'=>in_array($scenario,['wrong_post','supplement_wrong_post'],true) ? 'https://example.invalid' : $pair['post_url']]), $pair['publication_id']]);
$db->exec("INSERT INTO customers(id,display_name) VALUES(1,'Fixture')");
$db->prepare("INSERT INTO customer_channels(id,customer_id,project_key,channel,external_user_id,external_chat_id)
    VALUES(1,1,'anytour','max',?,?)")->execute([(string)($actor + (int)($scenario === 'wrong_actor')),(string)-$actor]);
$db->prepare("INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,external_chat_id,status,manager_id)
    VALUES(1,1,1,'anytour',1,'max',?,'manager',3)")->execute([(string)-$actor]);

require_once $root.'/services/ConversationRecordClock.php';
define('MAX_SEARCH_WEBHOOK_SECRET','fixture-max-secret');
$update = json_decode(file_get_contents('php://input'),true);
$eventType = 'max2_hotel_entry_observed';
$prior = null;
if ($scenario === 'write_error') {
    $db->exec("CREATE TRIGGER reject_optional BEFORE INSERT ON conversation_events
        WHEN NEW.event_type='max2_hotel_entry_observed' BEGIN SELECT RAISE(ABORT,'offline'); END");
}
if (in_array($scenario, ['already_used','other_conversation','actor_conflict'], true)) {
    $other = $scenario === 'other_conversation' ? 2 : 1;
    $entry = $scenario === 'actor_conflict' ? '1' : '91';
    $used = $scenario === 'actor_conflict' ? str_repeat('0',64) : $digest;
    $old = ConversationRecordClock::stamp(['version'=>1,'tag_sha256'=>$used], 1600000000);
    $db->prepare('INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json)
        VALUES (?,?,?,?,?)')->execute([$other,$eventType,'system','max2-entry:'.$entry,json_encode($old)]);
    $prior = $db->query("SELECT * FROM conversation_events WHERE event_type='max2_hotel_entry_observed'")->fetch();
}
if ($scenario === 'duplicate') {
    // Simulate an exact post entry whose webhook file deduplication has already expired.
    $post = ChannelPostEntryService::resolve('max', $payload);
    (new ChannelPostRegistryService($db))->recordEntry(1, $post, ChannelPostEntryService::eventKey('max',$update));
}
if ($scenario === 'test_actor') $db->exec('UPDATE conversations SET is_test=1');
$sent = [];
IntegrationRegistry::useMessenger(new MaxMessengerAdapter(static function($chat, $text) use (&$sent) {
    $sent[] = [$chat, $text];
    return true;
}));
$before = time();
ob_start();
MaxUpdateHandler::handle();
$reply = ob_get_clean();
$rows = $db->query('SELECT * FROM post_entries')->fetchAll(PDO::FETCH_ASSOC);
$row = count($rows) === 1 ? $rows[0] : null;
$receipts = $db->query("SELECT * FROM conversation_events WHERE event_type='max2_hotel_entry_observed'")->fetchAll(PDO::FETCH_ASSOC);
$r = $receipts[0] ?? null;
$at = ConversationRecordClock::read($r['payload_json'] ?? null);
$meta = is_file($traffic) ? json_decode(file_get_contents($traffic),true) : [];
$journal = $db->query('SELECT * FROM conversation_events')->fetchAll(PDO::FETCH_ASSOC);
$messages = $db->query('SELECT * FROM messages')->fetchAll(PDO::FETCH_ASSOC);
$tracked = ($meta['raw'] ?? '') === $payload && (MaxSearchApi::$funnel[0]['payload']['payload'] ?? '') === $payload;
$private = !str_contains(json_encode([$rows,$meta,$journal,$messages,MaxSearchApi::$funnel]),substr($tag,0,24));
$expectedNotice = $row && !in_array($scenario, ['duplicate','wrong_actor','test_actor'], true);
$notice = $expectedNotice
    ? count($messages) === 1 && $messages[0]['sender_type'] === 'system' && $messages[0]['direction'] === 'outbound'
        && preg_match('/менеджер/iu', $messages[0]['text']) && $sent === [[-$actor, $messages[0]['text']]]
    : !$messages && !$sent;
$unchanged = $reply === 'ok' && $private && $notice && !MaxSearchApi::$goals && !MaxSearchApi::$greetings
    && (int)$db->query("SELECT COUNT(*) FROM conversations WHERE id=1 AND status='manager' AND manager_id=3 AND source_id=1")->fetchColumn() === 1;
$canonical = ($scenario === 'duplicate' ? !$meta && !MaxSearchApi::$funnel : $tracked) && $row && $row['entry_key'] === hash('sha256','max|'.$map['post_bot_key'].'|'.ChannelPostEntryService::eventKey('max',$update));
echo json_encode([
    'safe'=>$unchanged, 'canonical'=>$canonical, 'rejected'=>!$row && !$meta && !$journal && !MaxSearchApi::$funnel,
    'new'=>$r && count($receipts)===1 && $row && $r['actor_type']==='system' && $r['actor_id']==='max2-entry:'.$row['id']
        && $r['conversation_id']===1 && $at>=$before && $at<=time()
        && json_decode($r['payload_json'],true)===ConversationRecordClock::stamp(['version'=>1,'tag_sha256'=>$digest],$at),
    'none'=>!$receipts,
    'unchanged'=>$prior && $receipts===[$prior],
]);
