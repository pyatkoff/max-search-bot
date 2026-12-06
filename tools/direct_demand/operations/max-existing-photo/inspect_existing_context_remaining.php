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
    $pairs = json_decode('[[80964,160,286,"https://max.ru/anytour/AaGcGD9TWvI","https://max.ru/channel_anytour/AaGeinoRLSQ",247,17603],[1422,1366,438,"https://max.ru/anytour/AaHVHjdHeHg","https://max.ru/channel_anytour/AaGpu8hXB30",4376,16999],[1111,4186,2527,"https://max.ru/anytour/AaJGhsXPOw8","https://max.ru/channel_anytour/AaHstcd-Byc",19384,8546],[135442,3882,2445,"https://max.ru/anytour/AaIXyZNJVro","https://max.ru/channel_anytour/AaHsDAuUcc8",17623,8163],[1428,1161,2426,"https://max.ru/anytour/AaHAQGDCCRU","https://max.ru/channel_anytour/AaHsCnKjHjI",3441,8144],[496,5,59,"https://max.ru/anytour/AaE_jd7RdA0","https://max.ru/channel_anytour/AaF1AfZ8WV0",7,71]]', true, 32, JSON_THROW_ON_ERROR);
    $mids = json_decode('["mid.ffffc1752b045fed01a24686c5cf3b0f","mid.ffffc1752b045fed01a23c05bf9e4bd8","mid.ffffc1752b045fed01a236eaab2876e6","mid.ffffc1752b045fed01a22cc516411081","mid.ffffc1752b045fed01a217c9934956ba","mid.ffffc1752b045fed01a20d8de8d10cd4","mid.ffffc1752b045fed01a2088530b23b30","mid.ffffc1752b045fed01a1fe56784d7997","mid.ffffc1752b045fed01a1f44fc171501c","mid.ffffc1752b045fed01a1f3377e2b0fa4","mid.ffffc1752b045fed01a1ef07318b24ee","mid.ffffc1752b045fed01a1d51e37477878","mid.ffffc1752b045fed01a1cfb1885120f5","mid.ffffc1752b045fed01a1c04060c20915","mid.ffffc1752b045fed01a1a61701d56e34","mid.ffffc1752b045fed01a1a19b3bef0f11","mid.ffffc1752b045fed01a19c183f535af2","mid.ffffc1752b045fed01a191dcf7090fc0","mid.ffffc1752b045fed01a186f75b4c5d6b","mid.ffffc1752b045fed01a1829e5e8c6a3e","mid.ffffc1752b045fed01a17763803462fe","mid.ffffc1752b045fed01a172aaccdc0caa","mid.ffffc1752b045fed01a1639bb063798b","mid.ffffc1752b045fed01a14f252c090523","mid.ffffc1752b045fed01a13f8dded1740d","mid.ffffc1752b045fed01a0ed2fa0f23a78","mid.ffffc1752b045fed01a0d351cefa761f","mid.ffffc1752b045fed01a0616513d132de","mid.ffffc1752b045fed01a0333776707dc5","mid.ffffc1752b045fed01a000436dba6794","mid.ffffc1752b045fed019fe696f02a29b7","mid.ffffc1752b045fed019f9df682123d5c","mid.ffffc1752b045fed019f83ac39637cf2","mid.ffffc1752b045fed019f83aa64501c5f","mid.ffffc1752b045fed019f6a2627a001b2","mid.ffffc1752b045fed019f5aa89db010e8","mid.ffffc1752b045fed019f3bef2b1e37c6","mid.ffffc1752b045fed019f0d5c5c1d7732","mid.ffffc1752b045fed019edeb1059c170f","mid.ffffc1752b045fed019ebadec62531e8","mid.ffffc1752b045fed019ea669e9811e09","mid.ffffc1752b045fed019ea665df5c3f56","mid.ffffc1752b045fed019e931e37c94ef4","mid.ffffc1752b045fed019e6e7d6d766da7","mid.ffffc1752b045fed019e550da9155d07","mid.ffffc1752b045fed019dfcb7664b5819","mid.ffffc1752b045fed019dce5edd66311d","mid.ffffc1752b045fed019d8b79260c4e08","mid.ffffc1752b045fed019d4d781d0966f7","mid.ffffc1752b045fed019d07130b9b2604","mid.ffffc1752b045fed019cdd28e89b2788","mid.ffffc1752b045fed019cb43a61517461","mid.ffffc1752b045fed019cb3ff4ab06241","mid.ffffc1752b045fed019ca9fdb2016b72"]', true, 32, JSON_THROW_ON_ERROR);
    $map = json_decode(file_get_contents($root . '/resources/max2-common-v2/canonical-map-v1055.json'), true, 32, JSON_THROW_ON_ERROR);
    maxEditNeed(($map['binding_count'] ?? 0) === 1055, 'canonical_map_changed');
    $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX);
    maxEditNeed(is_array($channel), 'main_channel_missing');

    $in = implode(',', array_fill(0, count($mids), '?'));
    $inventory = $pdo->prepare("SELECT p.external_message_id, v.state, JSON_UNQUOTE(JSON_EXTRACT(
        IF(JSON_VALID(v.snapshot_json), v.snapshot_json, '{}'), '$.metadata.hotel_catalog_id')) AS tv
        FROM post_publications p LEFT JOIN post_versions v ON p.current_version_id=v.id AND p.id=v.publication_id
        WHERE p.post_channel_id=? AND p.external_message_id IN ($in)");
    $inventory->execute(array_merge([MAIN_REGISTRY], $mids));
    $registered = $inventory->fetchAll(PDO::FETCH_ASSOC);
    $inventory->closeCursor();
    $unbound = [];
    foreach ($registered as $row) {
        if ((int)$row['tv'] === 0) {
            $unbound[] = [
                'url' => maxEditUrl($row['external_message_id'], MAIN_MAX),
                'state' => $row['state'],
                'tvid_field' => $row['tv'] === null ? 'missing' : 'present_not_positive',
            ];
        }
    }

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
        'prior_inventory_mids'=>count($mids),'registered_in_inventory'=>count($registered),'unbound_registered'=>$unbound,
        'new_posts'=>0,'db_writes'=>0,'provider_writes'=>0,'rows'=>$details]), "\n";
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D', $error->getMessage()) === 1
        ? $error->getMessage() : 'address_diagnostic_failed','new_posts'=>0,'db_writes'=>0,'provider_writes'=>0]), "\n";
    exit(2);
}
