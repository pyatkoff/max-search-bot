<?php
declare(strict_types=1);

use function AnyTour\TelegramHotelRevision\assertNativeRevisionChain;
use function AnyTour\TelegramHotelRevision\assertPromotedTarget;
use function AnyTour\TelegramHotelRevision\readInstalledRevisionRows;

require_once __DIR__.'/../tools/check_telegram_main_hotel_revision_live.php';
require_once __DIR__.'/../integrations/ChannelPostIncomingAdapter.php';

function liveRevisionFixtureChecks(): int
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE post_versions(id INTEGER PRIMARY KEY,publication_id INTEGER,state TEXT,snapshot_json TEXT,claim_token TEXT,claimed_at TEXT);
        CREATE TABLE post_publications(id INTEGER PRIMARY KEY,post_channel_id INTEGER,current_version_id INTEGER);
        CREATE TABLE post_observations(publication_id INTEGER,source_event_key TEXT,version_id INTEGER);');
    $url = 'https://t.me/anytour/321';
    $token = 'p_'.str_repeat('T', 24);
    $button = 'https://t.me/anyru_bot?start='.$token;
    $label = '✈️ Рассчитать на мои даты';
    $price = "💰 От 190 000 ₽ за двоих\n✈️ Вылет из Москвы 15.12.2026 · 7 ночей\n👥 2 взрослых\n🛏 Стандарт\n🍽 Всё включено\nЦена найдена мониторингом 01.12.2026, 13:45 МСК. Стоимость и наличие могут измениться.";
    $old = ['text'=>'Harbor Resort & Club 4*','title'=>'','post_url'=>$url,'metadata'=>['capability'=>'supported'],
        'raw_body'=>[],'attachments'=>[['provider'=>'telegram','type'=>'image','file_unique_id'=>'xyz_harbor_file']],
        'published_at'=>'2026-11-11T01:00:00Z','keyboard'=>[],'markup'=>[]];
    $saved = $old;
    $saved['text'] = 'The Harbor at sunrise';
    $saved['metadata'] += ['caption_correction_operation'=>'original-operation','source_event_id'=>'original-operation:telegram:11',
        'observation_kind'=>'authorized_admin_content_edit'];
    $saved['keyboard'] = [[['url'=>$button,'text'=>$label,'type'=>'link']]];
    $current = $saved;
    $current['text'] .= "\n\n".$price;
    $current['metadata']['source_event_id'] = 'promoted-price:11:100';
    $versions = $pdo->prepare("INSERT INTO post_versions VALUES(?,11,'sent',?,NULL,NULL)");
    foreach ([10=>$old, 20=>$saved, 30=>$current] as $id=>$snapshot) $versions->execute([$id,json_encode($snapshot)]);
    $events = $pdo->prepare('INSERT INTO post_observations VALUES(11,?,?)');
    foreach ([20=>$saved, 30=>$current] as $id=>$snapshot) $events->execute([hash('sha256',$snapshot['metadata']['source_event_id']),$id]);
    $pdo->exec('INSERT INTO post_publications VALUES(11,6,30)');
    $case = ['mid'=>'321','hotel_id'=>31,'hotel_title'=>'Harbor Resort & Club'];
    $m = ['version_id'=>10,'old_text'=>$old['text'],'new_text'=>$saved['text']];
    $o = ['version_id'=>20,'photo_signature'=>'telegram:xyz_harbor_file','previous_text_sha256'=>hash('sha256',$old['text']),
        'text_sha256'=>hash('sha256',$saved['text']),'button_text'=>$label];
    $n = ['publication_id'=>11,'current_version_id'=>30,'caption_sha256'=>hash('sha256',$current['text']),
        'button_sha256'=>hash('sha256',$button),'content_sha256'=>ChannelPostIncomingAdapter::contentFingerprint($current)];
    $channel = ['id'=>6,'bot_url'=>'https://t.me/anyru_bot','button_text'=>$label];
    $resolved = ['project_key'=>'anytour','platform'=>'telegram','bot_key'=>'anyru_bot','channel_id'=>'-1001845835645',
        'message_id'=>'321','publication_id'=>11,'version_id'=>30,'state'=>'sent','start_payload'=>$token,'channel'=>$channel,
        'snapshot'=>$current,'content_hash'=>$n['content_sha256']];
    $targets = [['hotel_id'=>31,'platform'=>'telegram','publication_id'=>11,'url'=>$url]];
    $check = static function () use ($pdo, $case, $m, $o, $n, $channel, $resolved, $targets): void {
        assertNativeRevisionChain($pdo,$case,$m,$o,$n,$channel,$resolved,'original-operation',$targets,1794358800);
    };
    $expectHold = static function (callable $work, string $reason): void {
        try { $work(); } catch (RuntimeException $error) {
            if ($error->getMessage() === $reason) return;
            throw $error;
        }
        throw new RuntimeException('Expected hold '.$reason);
    };
    $before = $pdo->query('SELECT TOTAL_CHANGES()')->fetchColumn();
    $check();
    if ($pdo->query('SELECT TOTAL_CHANGES()')->fetchColumn() !== $before) throw new RuntimeException('unexpected_write');
    $count = 1;
    $pdo->beginTransaction();
    try {
        $pdo->exec('UPDATE post_publications SET current_version_id=20 WHERE id=11; DELETE FROM post_observations WHERE version_id=30');
        $acceptedHash = ChannelPostIncomingAdapter::contentFingerprint($saved);
        $only = array_replace($n, ['current_version_id'=>20, 'caption_sha256'=>$o['text_sha256'], 'content_sha256'=>$acceptedHash]);
        $onOriginal = array_replace($resolved, ['version_id'=>20, 'snapshot'=>$saved, 'content_hash'=>$acceptedHash]);
        assertNativeRevisionChain($pdo,$case,$m,$o,$only,$channel,$onOriginal,'original-operation',$targets,1794358800);
        ++$count;
        $priceInSameId = array_replace($only, ['caption_sha256'=>$n['caption_sha256']]);
        $expectHold(static fn()=>assertNativeRevisionChain($pdo,$case,$m,$o,$priceInSameId,$channel,$onOriginal,
            'original-operation',$targets,1794358800), 'historical_snapshot_changed');
        ++$count;
    } finally {
        $pdo->rollBack();
    }
    foreach ([
        ["UPDATE post_versions SET publication_id=12 WHERE id=10",'historical_native_version_missing_or_held'],
        ["UPDATE post_versions SET state='unknown' WHERE id=20",'historical_native_version_missing_or_held'],
        ["UPDATE post_versions SET snapshot_json=json_set(snapshot_json,'$.text','Other Hotel') WHERE id=10",'historical_snapshot_changed'],
        ["UPDATE post_versions SET snapshot_json=json_set(snapshot_json,'$.metadata.hotel_catalog_id',88) WHERE id=20",'historical_hotel_identity_conflict'],
        ["UPDATE post_versions SET snapshot_json=json_set(snapshot_json,'$.metadata.source_event_id','unrelated:telegram:11') WHERE id=20",'live_revision_changed'],
        ["DELETE FROM post_observations WHERE version_id=20",'historical_edit_not_observed'],
        ["DELETE FROM post_observations WHERE version_id=30",'price_edit_origin_unconfirmed'],
        ["UPDATE post_versions SET claim_token='active' WHERE id=10",'historical_publication_held'],
        ["INSERT INTO post_versions VALUES(50,55,'sent','{\"metadata\":{\"hotel_catalog_id\":31}}',NULL,NULL);
          INSERT INTO post_publications VALUES(55,6,50)",'hotel_source_binding_duplicate_hotel'],
    ] as [$sql,$reason]) {
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $expectHold($check,$reason);
        $pdo->rollBack();
        ++$count;
    }
    $expectHold(static fn()=>assertPromotedTarget([],31,11,$url),'promoted_target_missing_or_ambiguous');
    $expectHold(static fn()=>assertPromotedTarget([...$targets,...$targets],31,11,$url),'promoted_target_missing_or_ambiguous');
    $expectHold(static fn()=>assertPromotedTarget([array_replace($targets[0],['publication_id'=>99])],31,11,$url),'promoted_target_conflict');
    $review = ['rows'=>[['mid'=>'777','state'=>'historical_identity_matches','public_unixtime'=>1794358800],
                        ['mid'=>'321','state'=>'historical_identity_matches','public_unixtime'=>1794358800]],
        'write_admission'=>false];
    $manifest = ['rows'=>[$m+['platform'=>'telegram','message_id'=>'321']], 'operation'=>'original-operation'];
    $original = ['posts'=>[$o+['platform'=>'telegram','message_id'=>'321']]];
    $native = ['finished_at_utc'=>gmdate(DATE_ATOM),'rows'=>[$n+['mid'=>'321']]];
    $result = readInstalledRevisionRows($review,[['mid'=>'777'],$case],$manifest,$original,$native,$targets,$pdo,
        static fn(array $row): array => [$channel,$resolved]);
    if ($result['rows'][0]['state'] !== 'held' || $result['rows'][1]['state'] !== 'historical_identity_confirmed_in_registry'
        || $result['production_writes'] !== 0 || $result['write_admission'] !== false || $pdo->inTransaction()) {
        throw new RuntimeException('incorrect_transactional_batch_result: '.json_encode($result));
    }
    return $count+4;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    echo 'OK '.liveRevisionFixtureChecks()." installed history read checks\n";
}
