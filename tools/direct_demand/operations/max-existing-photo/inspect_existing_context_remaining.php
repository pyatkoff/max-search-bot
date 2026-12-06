<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

function stableMedia(array $snapshot): ?array
{
    $videos = ChannelPostIncomingAdapter::maxVideoIds($snapshot);
    $keys = [];
    foreach ($snapshot['attachments'] ?? [] as $i => $item) {
        $type = $item['type'] ?? '';
        $id = $type === 'video' ? ($videos[$i] ?? '') : (string)($item['photo_id'] ?? '');
        if (!in_array($type, ['video', 'image'], true) || $id === '') {
            return null;
        }
        $keys[] = [$type, $id];
    }
    return $keys;
}

try {
    $app = 'abf9f4ad6f920a49e6b10d150f898b2166cce1ac';
    maxEditInstalled($app);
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
    $pairs = json_decode('[[80964,160,286,"https://max.ru/anytour/AaGcGD9TWvI","https://max.ru/channel_anytour/AaGeinoRLSQ",247,17603]]', true, 32, JSON_THROW_ON_ERROR);
    $map = json_decode(file_get_contents($root . '/resources/max2-common-v2/canonical-map-v1055.json'), true, 32, JSON_THROW_ON_ERROR);
    maxEditNeed(($map['binding_count'] ?? 0) === 1055, 'canonical_map_changed');
    $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX);
    maxEditNeed(is_array($channel), 'main_channel_missing');
    $details = [];
    foreach ($pairs as [$hotel, $targetId, $sourceId, $targetUrl, $sourceUrl, $oldTargetVersion, $oldSourceVersion]) {
        $row = ['hotel_id' => $hotel, 'target_url' => $targetUrl, 'source_url' => $sourceUrl];
        try {
            $target = $registry->publication($targetId);
            $source = $registry->publication($sourceId);
            maxEditNeed(is_array($target) && is_array($source) && ($target['state'] ?? '') === 'sent'
                && ($source['state'] ?? '') === 'sent' && (int)($target['channel']['id'] ?? 0) === MAIN_REGISTRY
                && (int)($source['channel']['id'] ?? 0) === HOTEL_REGISTRY, 'registry_identity_changed');
            $mid = $target['external_message_id'];
            $sourceMid = $source['external_message_id'];
            maxEditNeed(maxEditUrl($mid, MAIN_MAX) === $targetUrl && maxEditUrl($sourceMid, HOTEL_MAX) === $sourceUrl,
                'url_identity_changed');
            $targetRead = maxEditRead($mid, MAIN_MAX);
            $fresh = $targetRead['snapshot'];
            $from = maxEditRead($sourceMid, HOTEL_MAX)['snapshot'];
            $old = $target['snapshot'];
            $button = ChannelPostButtonTransport::buttonUrl($target);
            $label = ChannelPostButtonTransport::buttonLabel($target);
            $resolved = $registry->resolveToken(MAX_PROJECT, 'max', $target['bot_key'], $target['start_payload']);
            $liveHash = ChannelPostIncomingAdapter::contentFingerprint($fresh, $button, (string)$channel['bot_url']);
            $previousHashRecomputed = ChannelPostIncomingAdapter::contentFingerprint($old, $button, (string)$channel['bot_url']);
            $oldMedia = stableMedia($old);
            $liveMedia = stableMedia($fresh);
            $srcBinding = $map['bindings_by_post_id'][(string)$sourceId] ?? null;
            $matchingVersions = [];
            $history = $pdo->prepare('SELECT id,snapshot_json FROM post_versions WHERE publication_id=? ORDER BY id');
            $history->execute([$targetId]);
            $versions = $history->fetchAll(PDO::FETCH_ASSOC);
            $history->closeCursor();
            $freshMarkup = maxEditMarkupDigest($fresh['markup'] ?? []);
            foreach ($versions as $version) {
                $snapshot = json_decode((string)$version['snapshot_json'], true);
                if (is_array($snapshot) && ($snapshot['text'] ?? null) === ($fresh['text'] ?? null)
                    && $liveMedia !== null && stableMedia($snapshot) === $liveMedia
                    && maxEditMarkupDigest($snapshot['markup'] ?? []) === $freshMarkup) {
                    $matchingVersions[] = (int)$version['id'];
                }
            }
            $row += [
                'target_version' => (int)$target['version_id'],
                'source_version' => (int)$source['version_id'],
                'matches_original_registry_versions' => (int)$target['version_id'] === $oldTargetVersion
                    && (int)$source['version_id'] === $oldSourceVersion,
                'target_hotel_id' => (int)($old['metadata']['hotel_catalog_id'] ?? 0),
                'resolved_hotel_id' => (int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0),
                'token_resolves_same_mid' => ($resolved['message_id'] ?? null) === $mid,
                'same_current_button' => $button !== '' && ChannelPostIncomingAdapter::containsOnlyButton($fresh, $button, $label),
                'same_target_caption' => ($old['text'] ?? null) === ($fresh['text'] ?? null),
                'same_target_markup_sorted' => maxEditMarkupDigest($old['markup'] ?? []) === $freshMarkup,
                'same_target_stable_media' => $oldMedia !== null && $oldMedia === $liveMedia,
                'same_source_and_target_stable_media' => $liveMedia !== null && $liveMedia === stableMedia($from),
                'stored_hash' => (string)$target['content_hash'],
                'recomputed_registry_hash' => $previousHashRecomputed,
                'live_hash' => $liveHash,
                'same_fingerprint_with_current_adapter' => hash_equals($previousHashRecomputed, $liveHash),
                'raw_markup_exact' => ($old['markup'] ?? []) === ($fresh['markup'] ?? []),
                'creation_timestamp_exact' => ($old['raw_body']['timestamp'] ?? null) === ($targetRead['message']['timestamp'] ?? null),
                'snapshot_url_exact' => ($old['post_url'] ?? null) === $targetUrl,
                'same_public_link' => ($old['metadata']['link'] ?? null) === ($fresh['metadata']['link'] ?? null),
                'same_target_fingerprint' => hash_equals((string)$target['content_hash'], $liveHash),
                'compatible_semantic_versions' => $matchingVersions,
                'canonical_source_binding' => is_array($srcBinding) && (int)($srcBinding['hotel_id'] ?? 0) === $hotel
                    && ($srcBinding['post_url'] ?? '') === $sourceUrl && ($srcBinding['offer_id'] ?? '') === 'max_' . $hotel,
            ];
        } catch (Throwable $error) {
            $row['held'] = preg_match('/\A[a-z_]{1,90}\z/D', $error->getMessage()) === 1
                ? $error->getMessage() : 'address_read_failed';
        }
        $details[] = $row;
    }
    $pdo->rollBack();
    echo maxEditJson(['state'=>'diagnosed','application_sha'=>$app,'observed_at'=>gmdate(DATE_ATOM),
        'new_posts'=>0,'db_writes'=>0,'provider_writes'=>0,'rows'=>$details]), "\n";
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D', $error->getMessage()) === 1
        ? $error->getMessage() : 'address_diagnostic_failed','new_posts'=>0,'db_writes'=>0,'provider_writes'=>0]), "\n";
    exit(2);
}
