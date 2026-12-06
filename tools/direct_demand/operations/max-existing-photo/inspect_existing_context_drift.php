<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

function existingDriftShape(array $s): array
{
    $parts = [];
    foreach ($s['attachments'] ?? [] as $m) {
        $parts[] = [
            'kind'=>$m['type'] ?? $m['kind'] ?? '',
            'id_hash'=>hash('sha256', maxEditJson([$m['photo_id'] ?? null, $m['video_id'] ?? null, $m['token'] ?? null])),
        ];
    }
    return $parts;
}

try {
    maxEditInstalled('abf9f4ad6f920a49e6b10d150f898b2166cce1ac');
    $root = getcwd();
    ob_start();
    try {
        require $root . '/config.php';
        require_once $root . '/services/ChannelPostRuntime.php';
    } finally {
        ob_end_clean();
    }
    $pdo = ConversationDb::connection();
    maxEditNeed($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') !== false
        && $pdo->beginTransaction(), 'read_only_snapshot_unavailable');
    $registry = new ChannelPostRegistryService($pdo);
    $plan = json_decode('[{"hotel_id":80964,"name":"Meraki Resort Sharm","target_mid":"mid.ffffc1752b045fed01a19c183f535af2","target_url":"https://max.ru/anytour/AaGcGD9TWvI","target_publication":160,"target_version":247,"source_mid":"mid.ffffb6caf0606fed01a19e8a7a112d24","source_url":"https://max.ru/channel_anytour/AaGeinoRLSQ","source_publication":286,"source_version":17603,"current_route":"https://max.ru/channel_anytour/AaGeinoRLSQ"},{"hotel_id":1422,"name":"Papillon Zeugma","target_mid":"mid.ffffc1752b045fed01a1d51e37477878","target_url":"https://max.ru/anytour/AaHVHjdHeHg","target_publication":1366,"target_version":4376,"source_mid":"mid.ffffb6caf0606fed01a1a9bbc857077d","source_url":"https://max.ru/channel_anytour/AaGpu8hXB30","source_publication":438,"source_version":16999,"current_route":"https://max.ru/anytour/AaHVHjdHeHg"}]',true,32,JSON_THROW_ON_ERROR);
    $result = [];
    try {
        $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX);
        foreach ($plan as $input) {
            $id = $input['target_publication'];
            $mid = $input['target_mid'];
            $p = $registry->publication($id);
            maxEditNeed(($p['external_message_id'] ?? '') === $mid
                && (int)($p['version_id'] ?? 0) === $input['target_version'], 'existing_target_identity_changed');
            $old = $p['snapshot'];
            $native = maxEditRead($mid, MAIN_MAX);
            $fresh = $native['snapshot'];
            $link = ChannelPostButtonTransport::buttonUrl($p);
            $label = ChannelPostButtonTransport::buttonLabel($p);
            $currentHash = ChannelPostIncomingAdapter::contentFingerprint($fresh, $link, (string)$channel['bot_url']);
            $q = $pdo->prepare('SELECT id FROM post_versions WHERE publication_id=? AND content_hash=? ORDER BY id');
            $q->execute([$id,$currentHash]);
            $versions = array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
            $q->closeCursor();
            $s1 = (string)($old['text'] ?? '');
            $s2 = (string)($fresh['text'] ?? '');
            $same = $s1 === $s2;
            if (!$same) {
                similar_text(mb_substr($s1,0,1800,'UTF-8'), mb_substr($s2,0,1800,'UTF-8'), $percent);
            }
            $result[] = ['hotel_id'=>$input['hotel_id'],'target_url'=>$input['target_url'],
                'target_version'=>(int)$p['version_id'],'previous_hash'=>$p['content_hash'],'actual_hash'=>$currentHash,
                'same_text'=>$same,'text_similarity_percent'=>$same ? 100 : round($percent,1),
                'stored_text_length'=>mb_strlen($s1,'UTF-8'),'current_text_length'=>mb_strlen($s2,'UTF-8'),
                'same_markup'=>($old['markup'] ?? []) === ($fresh['markup'] ?? []),
                'stored_media'=>existingDriftShape($old),'current_media'=>existingDriftShape($fresh),
                'button_still_same'=>ChannelPostIncomingAdapter::containsOnlyButton($fresh,$link,$label),
                'same_native_timestamp'=>($old['raw_body']['timestamp'] ?? null) === ($native['message']['timestamp'] ?? null),
                'stored_versions_matching_live'=>$versions];
        }
    } finally {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'diagnosed','new_posts'=>0,'db_writes'=>0,'provider_writes'=>0,'rows'=>$result]), "\n";
} catch (Throwable $e) {
    $reason=$e->getMessage();
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D',$reason) ? $reason : 'native_delta_read_failed',
        'new_posts'=>0,'db_writes'=>0,'provider_writes'=>0]), "\n";
    exit(2);
}
