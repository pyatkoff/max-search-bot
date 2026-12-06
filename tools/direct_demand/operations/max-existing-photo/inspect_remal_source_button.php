<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

function projectPreimage(array $registered, array $live, array $channel): array
{
    $saved = $registered['snapshot'];
    $snapshot = $live['snapshot'];
    $url = ChannelPostButtonTransport::buttonUrl($registered);
    $label = ChannelPostButtonTransport::buttonLabel($registered);
    $fingerprint = ChannelPostIncomingAdapter::contentFingerprint($snapshot, $url, (string)$channel['bot_url']);
    $storedProjection = ChannelPostIncomingAdapter::contentFingerprint($saved, $url, (string)$channel['bot_url']);
    return [
        'exact_button'=>$url !== '' && ChannelPostIncomingAdapter::containsOnlyButton($snapshot, $url, $label),
        'stored_native_hash_equal'=>hash_equals((string)$registered['content_hash'], $fingerprint),
        'recomputed_native_hash_equal'=>hash_equals($storedProjection, $fingerprint),
        'stored_projection_sha256'=>$storedProjection,
        'native_projection_sha256'=>$fingerprint,
        'text_equal'=>($saved['text'] ?? null) === ($snapshot['text'] ?? null),
        'markup_equal'=>($saved['markup'] ?? []) === ($snapshot['markup'] ?? []),
        'timestamp_equal'=>($saved['raw_body']['timestamp'] ?? null) === ($live['message']['timestamp'] ?? null),
        'attachment_types'=>array_column($snapshot['attachments'] ?? [], 'type'),
        'source_body_sha256'=>hash('sha256', (string)($snapshot['text'] ?? '')),
    ];
}

function remalButtonEvidence(array $registered, array $live, ChannelPostRegistryService $registry): array
{
    $savedUrl = ChannelPostButtonTransport::buttonUrl($registered);
    $savedLabel = ChannelPostButtonTransport::buttonLabel($registered);
    $buttons = [];
    foreach ($live['snapshot']['keyboard'] ?? [] as $row) {
        foreach ($row as $button) {
            if (is_array($button)) $buttons[] = $button;
        }
    }
    $evidence = [];
    foreach ($buttons as $button) {
        $url = is_string($button['url'] ?? null) ? $button['url'] : '';
        $label = is_string($button['text'] ?? null) ? $button['text'] : '';
        $actual = parse_url($url);
        $expected = parse_url($savedUrl);
        $sameDestination = is_array($actual) && is_array($expected)
            && ($actual['scheme'] ?? '') === 'https' && ($actual['host'] ?? '') === 'max.ru'
            && ($actual['path'] ?? null) === ($expected['path'] ?? '');
        $resolved = null;
        if ($sameDestination && preg_match('/\Astart=(p_[A-Za-z0-9_-]{24})\z/D', (string)($actual['query'] ?? ''), $m) === 1) {
            $resolved = ChannelPostEntryService::resolve('max', $m[1], $registry);
        }
        $evidence[] = [
            'type'=>$button['type'] ?? null, 'url_host'=>is_array($actual) ? ($actual['host'] ?? null) : null,
            'same_button_url'=>hash_equals($savedUrl, $url), 'same_button_label'=>hash_equals($savedLabel, $label),
            'same_bot_destination'=>$sameDestination,
            'same_publication_token'=>is_array($resolved) && (int)($resolved['publication_id'] ?? 0) === (int)$registered['publication_id']
                && (int)($resolved['version_id'] ?? 0) === (int)$registered['version_id']
                && ($resolved['message_id'] ?? null) === $registered['external_message_id'],
            'resolved_hotel_id'=>(int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0),
            'url_sha256'=>hash('sha256', $url), 'label_sha256'=>hash('sha256', $label),
        ];
    }
    return ['expected_url_sha256'=>hash('sha256', $savedUrl), 'expected_label_sha256'=>hash('sha256', $savedLabel),
        'button_count'=>count($buttons), 'buttons'=>$evidence];
}

try {
    $app = 'bdd5cb023bf0c6252bf40506ffbb8d62359c2d8f';
    maxEditInstalled($app);
    ob_start();
    try {
        require getcwd() . '/config.php';
        require_once getcwd() . '/services/ChannelPostRuntime.php';
        require_once getcwd() . '/services/ChannelPostEntryService.php';
    } finally {
        ob_end_clean();
    }
    $pdo = ConversationDb::connection();
    maxEditNeed($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') !== false
        && $pdo->beginTransaction(), 'read_only_snapshot_unavailable');
    $registry = new ChannelPostRegistryService($pdo);
    $rows = [];
    try {
        $inputs = [[496,5,7,59,71,"Sunrise Remal Resort","https://anytour.online/poisk-turov-tg/c08jy8t9n7/"]];
        foreach ($inputs as [$hotel,$dst,$dstVersion,$src,$srcVersion,$name,$form]) {
            $big = $registry->publication($dst);
            $small = $registry->publication($src);
            maxEditNeed(($big['state'] ?? '') === 'sent' && ($small['state'] ?? '') === 'sent'
                && (int)($big['channel']['id'] ?? 0) === MAIN_REGISTRY && (int)($small['channel']['id'] ?? 0) === HOTEL_REGISTRY
                && (int)$big['version_id'] === $dstVersion && (int)$small['version_id'] === $srcVersion, 'publication_identity_changed');

            $bigLive = maxEditRead($big['external_message_id'], MAIN_MAX);
            $smallLive = maxEditRead($small['external_message_id'], HOTEL_MAX);
            $bigChannel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX);
            $smallChannel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, HOTEL_MAX);
            $bigProof = projectPreimage($big, $bigLive, $bigChannel);
            $smallProof = projectPreimage($small, $smallLive, $smallChannel);
            $bigResolved = ChannelPostEntryService::resolve('max', $big['start_payload'], $registry);
            $smallResolved = ChannelPostEntryService::resolve('max', $small['start_payload'], $registry);
            $smallTitle = mb_substr(trim((string)$smallLive['snapshot']['text']),0,220);
            $links = array_column($bigLive['snapshot']['markup'] ?? [], 'url');
            $smallLinks = array_column($smallLive['snapshot']['markup'] ?? [], 'url');
            $rows[]=[
                'hotel_id'=>$hotel,
                'target_url'=>maxEditUrl($big['external_message_id'],MAIN_MAX),
                'source_url'=>maxEditUrl($small['external_message_id'],HOTEL_MAX),
                'target_mid'=>$big['external_message_id'], 'source_mid'=>$small['external_message_id'],
                'target_publication'=>$dst, 'target_version'=>$dstVersion, 'source_publication'=>$src, 'source_version'=>$srcVersion,
                'target_form_present'=>in_array($form,$links,true),
                'same_form_present_in_source'=>in_array($form,$smallLinks,true),
                'source_header_contains_hotel'=>mb_stripos($smallTitle,$name)!==false,
                'source_header'=>preg_split('/\R/u',$smallTitle,2)[0]??'',
                'target_token_exact'=>($bigResolved['message_id']??'')===$big['external_message_id']
                    && (int)($bigResolved['version_id']??0)===$dstVersion,
                'source_token_exact'=>($smallResolved['message_id']??'')===$small['external_message_id']
                    && (int)($smallResolved['version_id']??0)===$srcVersion,
                'target_hotel_id'=>(int)($bigResolved['snapshot']['metadata']['hotel_catalog_id']??0),
                'source_hotel_id'=>(int)($smallResolved['snapshot']['metadata']['hotel_catalog_id']??0),
                'target_preimage'=>$bigProof,'source_preimage'=>$smallProof,
                'source_button_difference'=>remalButtonEvidence($small, $smallLive, $registry),
            ];
        }
    } finally {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'diagnosed','application_sha'=>$app,'rows'=>$rows,'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
} catch (Throwable $e) {
    $reason=$e->getMessage();
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D', $reason) ? $reason : 'native_preimage_read_failed',
        'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
    exit(2);
}
