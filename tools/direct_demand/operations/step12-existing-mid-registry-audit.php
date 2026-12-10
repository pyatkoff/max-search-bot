<?php
declare(strict_types=1);

require getcwd() . '/config.php';
require_once getcwd() . '/services/ConversationDb.php';
require_once getcwd() . '/config/AnyTourPublisherV36WavePlan.php';

function audit(array $mids): void
{
    if (count($mids) !== 227 || count(array_unique($mids)) !== 227
        || array_filter($mids, static fn($mid): bool => !is_int($mid) || $mid < 1 || $mid > 1819)) {
        throw new RuntimeException('unexpected_target_scope');
    }
    $app = trim((string)shell_exec('git rev-parse HEAD'));
    if (!preg_match('/\A[a-f0-9]{40}\z/D', $app)) throw new RuntimeException('app_not_identified');
    $db = ConversationDb::connection();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $db->inTransaction()) {
        throw new RuntimeException('expected_native_database');
    }
    $db->exec('START TRANSACTION READ ONLY');
    try {
        $channel = $db->query("SELECT pc.id,pc.config_version,pc.is_enabled FROM post_channels pc
            JOIN projects p ON p.id=pc.project_id WHERE pc.id=6 AND p.project_key='anytour'
            AND pc.platform='telegram' AND pc.bot_key='anyru_bot' AND pc.channel_id='-1001845835645'")
            ->fetchAll(PDO::FETCH_ASSOC);
        if (count($channel)!==1) throw new RuntimeException('channel_identity_changed');
        $marks = implode(',', array_fill(0, count($mids), '?'));
        $query = $db->prepare("SELECT pp.external_message_id, pp.id, pp.current_version_id,
                v.state, v.write_attempts, v.error_reason, v.snapshot_json,
                (SELECT COUNT(*) FROM post_versions h WHERE h.publication_id=pp.id
                    AND (h.state IN ('claimed','write_started','unknown') OR h.claim_token IS NOT NULL)) AS unresolved
            FROM post_publications pp LEFT JOIN post_versions v
                ON v.id=pp.current_version_id AND v.publication_id=pp.id
            WHERE pp.post_channel_id=6 AND pp.external_message_id IN ($marks)");
        $query->execute(array_map('strval',$mids));
        $indexed = [];
        foreach ($query as $item) $indexed[(int)$item['external_message_id']] = $item;
        $results=[];
        foreach ($mids as $mid) {
            $item=$indexed[$mid]??null;
            $snap = is_string($item['snapshot_json']??null) ? json_decode($item['snapshot_json'],true,64,JSON_THROW_ON_ERROR) : null;
            $raw=$snap['raw_body']??[];
            $meta=$snap['metadata']??[];
            $types=array_values(array_filter(array_map(static fn(array $a):string=>(string)($a['type']??''),$snap['attachments']??[])));
            $nativePresent=(string)($raw['message_id']??'')===(string)$mid
                && (string)($raw['chat']['id']??'')==='-1001845835645';
            $service = array_intersect(['pinned_message','new_chat_title','new_chat_photo','delete_chat_photo','channel_chat_created','migrate_to_chat_id','migrate_from_chat_id'],array_keys($raw));
            $op = AnyTourPublisherV36WavePlan::transferJournalPath((string)$mid);
            $results[]=['mid'=>$mid,'publication'=>isset($item['id'])?(int)$item['id']:null,
                'current_version'=>isset($item['current_version_id'])?(int)$item['current_version_id']:null,
                'state'=>$item['state']??null,'write_attempts'=>isset($item['write_attempts'])?(int)$item['write_attempts']:null,
                'unresolved'=>(int)($item['unresolved']??0),
                'raw_identity_verified'=>$nativePresent,'types'=>$types,
                'group'=>(string)($snap['media_group_id']??$meta['media_group_id']??$raw['media_group_id']??'')!=='',
                'service_event'=>$service!==[],
                'protected_content'=>!empty($raw['has_protected_content'])||!empty($raw['is_paid_post']),
                'hotel_id'=>isset($meta['hotel_catalog_id'])?(int)$meta['hotel_catalog_id']:null,
                'capability_reason'=>$meta['capability_reason']??null,
                'keyboard_rows'=>isset($snap['keyboard']) ? count($snap['keyboard']) : null,
                'transfer_journal_present'=>is_file($op)];
        }
        echo json_encode(['application_sha'=>$app,'channel'=>$channel[0],'provider_writes'=>0,'feed_writes'=>0,
            'route_writes'=>0,'supplier_calls'=>0,'rows'=>$results],JSON_THROW_ON_ERROR)."\n";
    } finally { $db->exec('ROLLBACK'); }
}
