<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

const SUNNY_MAX_PUBLICATION = 4104;
const SUNNY_MAX_HOTEL = 473;
const SUNNY_MAX_ORIGINAL_VERSION = 19032;
const SUNNY_MAX_NATIVE_VERSION = 19033;
const SUNNY_MAX_MID = 'mid.ffffc1752b045fed019e4a6c10843f00';
const SUNNY_MAX_URL = 'https://max.ru/anytour/AZ5KbBCEPwA';
const SUNNY_MAX_CONTENT = 'fd212c8c9e8a391fbb8414b4d54ecdfb7445fda62af97d1e8438b474814e621d';
const SUNNY_MAX_DATE = 1779365056644;
const SUNNY_MAX_COMPLETION = 'existing_max_hotel_context_restored_v1';

/** Restore only facts from the exact editor receipt; retain the native snapshot. */
function sunnyDaysContextSnapshot(array $original, array $current): array
{
    $metadata = $original['metadata'] ?? [];
    maxEditNeed(($metadata['hotel_catalog_id'] ?? null) === SUNNY_MAX_HOTEL
        && ($metadata['logical_id'] ?? '') === 'commercial-main-hotel-473-v1'
        && ($original['post_url'] ?? '') === SUNNY_MAX_URL
        && (int)($current['metadata']['hotel_catalog_id'] ?? 0) === 0
        && ($current['post_url'] ?? '') === '', 'sunny_context_preimage_changed');
    $current['metadata']['hotel_catalog_id'] = SUNNY_MAX_HOTEL;
    $current['metadata']['logical_id'] = $metadata['logical_id'];
    $current['post_url'] = SUNNY_MAX_URL;
    return $current;
}

function sunnyDaysContextRun(array $args): array
{
    $mode = $args[1] ?? '';
    $app = $args[2] ?? '';
    $expectedCheckpoint = $args[3] ?? '';
    $apply = $mode === '--apply';
    maxEditNeed(in_array($mode, ['--check','--apply'], true)
        && preg_match('/\A[a-f0-9]{40}\z/D', $app) === 1
        && ($apply ? count($args) === 4 && preg_match('/\A[a-f0-9]{64}\z/D', $expectedCheckpoint) === 1
            : count($args) === 3), 'exact_mode_and_app_required');
    $leasePath = '/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl';
    $lease = $apply ? maxEditBatchLease($leasePath, true) : null;
    $pdo = null;
    $lock = '';
    $locked = false;
    try {
        maxEditInstalled($app);
        $root = getcwd();
        ob_start();
        try {
            require $root . '/config.php';
            require_once $root . '/services/ChannelPostRuntime.php';
            require_once $root . '/services/ChannelPostEntryService.php';
        } finally {
            ob_end_clean();
        }
        $pdo = ConversationDb::connection();
        $registry = new ChannelPostRegistryService($pdo);
        if ($apply) {
            $lock = ChannelPostRegistryService::reviewedMaxMediaLockName(SUNNY_MAX_MID);
            $mutex = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $mutex->execute([$lock]);
            $locked = (int)$mutex->fetchColumn() === 1;
            $mutex->closeCursor();
            maxEditNeed($locked, 'same_target_edit_in_progress');
        } else {
            maxEditNeed($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') !== false,
                'read_only_snapshot_unavailable');
        }
        maxEditNeed($pdo->beginTransaction(), 'sunny_transaction_unavailable');
        $record = $pdo->prepare('SELECT id,external_message_id,post_channel_id,current_version_id FROM post_publications WHERE id=?'
            . ($apply ? ' FOR UPDATE' : ''));
        $record->execute([SUNNY_MAX_PUBLICATION]);
        $identity = $record->fetch(PDO::FETCH_ASSOC);
        $record->closeCursor();
        maxEditNeed($identity && $identity['external_message_id'] === SUNNY_MAX_MID
            && (int)$identity['post_channel_id'] === MAIN_REGISTRY, 'sunny_identity_changed');
        $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX);
        $publication = $registry->publication(SUNNY_MAX_PUBLICATION);
        maxEditNeed(is_array($channel) && (int)$channel['id'] === MAIN_REGISTRY
            && is_array($publication) && ($publication['state'] ?? '') === 'sent'
            && ($publication['content_hash'] ?? '') === SUNNY_MAX_CONTENT, 'sunny_channel_or_publication_changed');
        $read = maxEditRead(SUNNY_MAX_MID, MAIN_MAX);
        $snapshot = $read['snapshot'];
        $button = ChannelPostButtonTransport::buttonUrl($publication);
        $botUrl = (string)$channel['bot_url'];
        maxEditNeed(($read['message']['timestamp'] ?? null) === SUNNY_MAX_DATE
            && $button !== '' && ChannelPostIncomingAdapter::containsOnlyButton(
                $snapshot, $button, ChannelPostButtonTransport::buttonLabel($publication))
            && hash_equals(SUNNY_MAX_CONTENT, ChannelPostIncomingAdapter::contentFingerprint($snapshot, $button, $botUrl)),
            'sunny_native_preimage_changed');
        $context = ChannelPostEntryService::resolve('max', $publication['start_payload'], $registry);
        maxEditNeed(is_array($context) && (int)$context['publication_id'] === SUNNY_MAX_PUBLICATION,
            'sunny_context_publication_changed');
        $base = ['hotel_id'=>SUNNY_MAX_HOTEL,'publication_id'=>SUNNY_MAX_PUBLICATION,
            'target_mid'=>SUNNY_MAX_MID,'target_url'=>SUNNY_MAX_URL,'application_sha'=>$app,'new_posts'=>0,'provider_writes'=>0];
        if ((int)($context['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === SUNNY_MAX_HOTEL
            && ($publication['receipt']['completion_kind'] ?? '') === SUNNY_MAX_COMPLETION) {
            $pdo->rollBack();
            return ['state'=>'already_restored','version_id'=>(int)$publication['version_id'],'db_writes'=>0] + $base;
        }
        maxEditNeed((int)$identity['current_version_id'] === SUNNY_MAX_NATIVE_VERSION
            && (int)$context['version_id'] === SUNNY_MAX_NATIVE_VERSION
            && (int)($context['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === 0,
            'sunny_context_version_changed');
        $history = $pdo->prepare('SELECT id,version_number,state,write_attempts,content_hash,snapshot_json
            FROM post_versions WHERE publication_id=? AND id IN (?,?) ORDER BY id');
        $history->execute([SUNNY_MAX_PUBLICATION,SUNNY_MAX_ORIGINAL_VERSION,SUNNY_MAX_NATIVE_VERSION]);
        $versions = $history->fetchAll(PDO::FETCH_ASSOC);
        $history->closeCursor();
        maxEditNeed(count($versions) === 2 && array_column($versions,'state') === ['sent','sent']
            && array_map('intval',array_column($versions,'write_attempts')) === [1,0]
            && array_column($versions,'content_hash') === [SUNNY_MAX_CONTENT,SUNNY_MAX_CONTENT],
            'sunny_original_transfer_unavailable');
        $original = json_decode($versions[0]['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
        $current = json_decode($versions[1]['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
        $after = sunnyDaysContextSnapshot($original, $current);
        $conflicts = $pdo->prepare("SELECT COUNT(*) FROM post_publications p JOIN post_versions v
            ON p.current_version_id=v.id AND p.id=v.publication_id WHERE p.post_channel_id=4 AND p.id<>?
            AND CASE WHEN JSON_VALID(v.snapshot_json) THEN JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json,'$.metadata.hotel_catalog_id')) END=?");
        $conflicts->execute([SUNNY_MAX_PUBLICATION,(string)SUNNY_MAX_HOTEL]);
        maxEditNeed((int)$conflicts->fetchColumn() === 0, 'sunny_duplicate_hotel_binding');
        $conflicts->closeCursor();
        $inFlight = $pdo->prepare("SELECT COUNT(*) FROM post_versions WHERE publication_id=?
            AND (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)");
        $inFlight->execute([SUNNY_MAX_PUBLICATION]);
        maxEditNeed((int)$inFlight->fetchColumn() === 0, 'sunny_publication_held');
        $inFlight->closeCursor();
        $checkpoint = hash('sha256', maxEditJson($base + ['current_version_id'=>SUNNY_MAX_NATIVE_VERSION,
            'original_version_id'=>SUNNY_MAX_ORIGINAL_VERSION, 'content_hash'=>SUNNY_MAX_CONTENT,
            'button_sha256'=>hash('sha256',$button), 'config_version'=>(int)$channel['config_version']]));
        if (!$apply) {
            $pdo->rollBack();
            return ['state'=>'ready_read_only','checkpoint_sha256'=>$checkpoint,'db_writes'=>0] + $base;
        }
        maxEditNeed(hash_equals($checkpoint, $expectedCheckpoint), 'sunny_approved_checkpoint_changed');
        maxEditInstalled($app);
        maxEditAssertLeaseIdentity($lease, $leasePath);
        $receipt = ['completion_kind'=>SUNNY_MAX_COMPLETION,'prior_version_id'=>SUNNY_MAX_NATIVE_VERSION,
            'original_edit_version_id'=>SUNNY_MAX_ORIGINAL_VERSION,'hotel_id'=>SUNNY_MAX_HOTEL,'write_attempts'=>0,'request_count'=>0];
        $now = gmdate('Y-m-d H:i:s');
        $append = $pdo->prepare("INSERT INTO post_versions
            (publication_id,version_number,content_hash,snapshot_json,state,write_attempts,error_reason,receipt_json,created_at,updated_at)
            VALUES (?,?,?,?,'sent',0,'',?,?,?)");
        $append->execute([SUNNY_MAX_PUBLICATION,(int)$versions[1]['version_number']+1,SUNNY_MAX_CONTENT,
            maxEditJson($after),maxEditJson($receipt),$now,$now]);
        $version = (int)$pdo->lastInsertId();
        $move = $pdo->prepare('UPDATE post_publications SET current_version_id=? WHERE id=? AND current_version_id=?');
        $move->execute([$version,SUNNY_MAX_PUBLICATION,SUNNY_MAX_NATIVE_VERSION]);
        maxEditNeed($move->rowCount() === 1, 'sunny_context_version_changed');
        $observed = $pdo->prepare('INSERT INTO post_observations (publication_id,source_event_key,version_id,created_at) VALUES (?,?,?,?)');
        $observed->execute([SUNNY_MAX_PUBLICATION,hash('sha256',SUNNY_MAX_COMPLETION.':'.$checkpoint),$version,$now]);
        $resolved = ChannelPostEntryService::resolve('max', $publication['start_payload'], $registry);
        maxEditNeed(is_array($resolved) && (int)$resolved['publication_id'] === SUNNY_MAX_PUBLICATION
            && (int)$resolved['version_id'] === $version && $resolved['snapshot'] === $after
            && ChannelPostButtonTransport::buttonUrl($registry->publication(SUNNY_MAX_PUBLICATION)) === $button,
            'sunny_repaired_context_unconfirmed');
        $pdo->commit();
        return ['state'=>'restored','version_id'=>$version,'db_writes'=>1] + $base;
    } finally {
        if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
        if ($locked) {
            $exit = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $exit->execute([$lock]);
            $exit->closeCursor();
        }
        if (is_resource($lease)) fclose($lease);
    }
}

if (PHP_SAPI === 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        echo maxEditJson(sunnyDaysContextRun($argv)), "\n";
    } catch (Throwable $e) {
        $reason = $e->getMessage();
        echo maxEditJson(['state'=>'stopped_or_unconfirmed','reason'=>preg_match('/\A[a-z_]{1,90}\z/D',$reason)
            ? $reason : 'sunny_context_operation_failed','provider_writes'=>0,'new_posts'=>0]), "\n";
        exit(2);
    }
}
