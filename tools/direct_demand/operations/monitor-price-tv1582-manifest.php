<?php
declare(strict_types=1);

/** Reproduce the original ordinary editor's JSON, including key order and escaping. */
function monitor_tv1582_manifest_bytes(array $row, array $snapshot, array $price, array $before): string {
    $r = array_intersect_key($row, array_flip(['key','hotel_id','tourvisor_hotel_id','logical_id','original_publication_operation','cover_sha256']));
    $r['channel_texts'] = [];
    foreach (['max','telegram'] as $channel) {
        $old = $before[$channel]['snapshot']['text'];
        $text = monitor_hook_draft($row['templates'][$channel], $price);
        $r['channel_texts'][$channel] = [
            'old_text'=>$old, 'old_text_sha256'=>hash('sha256', $old),
            'new_text'=>$text, 'new_text_sha256'=>hash('sha256', $text),
            'original_text_sha256'=>$row['original_text_sha256'],
            'expected_version_id'=>(int)$before[$channel]['version_id'], 'expected_post_url'=>$row['posts'][$channel],
        ];
    }
    return json_encode(['operation'=>monitor_price_operation($price), 'price_basis'=>'scheduled_monitor_result',
        'monitor_snapshot'=>$snapshot, 'button_text'=>'✈️ Узнать стоимость тура', 'feed_binding'=>$row['feed_binding'],
        'rows'=>[$r]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Read the immutable old MAX version and untouched Telegram; this function cannot publish. */
function monitor_tv1582_original_manifest(array $row, array $child, ChannelPostRegistryService $registry, int $now): string {
    $record = '090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
    $manifest = '7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770';
    $maxMid = 'mid.ffffb6caf0606fed01a1a3748c2128f9';
    $urls = ['max'=>'https://max.ru/channel_anytour/AaGjdIwhKPk', 'telegram'=>'https://t.me/any_toour/147'];
    monitor_price_require(($child['operation'] ?? null) === 'commercial-monitor-price-h1582-'.$record
        && ($child['manifest_hash'] ?? null) === $manifest && ($row['key'] ?? null) === 'voyage-belek'
        && ($row['tourvisor_hotel_id'] ?? null) === 1582 && ($row['hotel_id'] ?? null) === 1582
        && ($row['logical_id'] ?? null) === 'commercial-voyage-belek-1582-v1' && ($row['posts'] ?? null) === $urls
        && ($row['feed_binding'] ?? null) === ($child['feed_binding'] ?? null)
        && ($child['feed_binding']['posts'] ?? null) === $urls, 'tv1582_original_manifest_binding_stop');
    $plan = $child['posts']['max:voyage-belek']['plan'] ?? [];
    $oldVersion = $plan['old_version_id'] ?? null;
    monitor_price_require(is_int($oldVersion) && $oldVersion > 0 && $oldVersion !== 19357
        && ($plan['message_id'] ?? null) === $maxMid && ($plan['publication_id'] ?? null) === 380
        && ($plan['post_url'] ?? null) === $urls['max'], 'tv1582_original_max_version_stop');

    // The saved export is historical evidence. The caller checks the current export independently.
    $snapshot = $child['monitor_snapshot'] ?? [];
    $price = monitor_price_observation($snapshot, 1582, monitor_price_time($snapshot['generatedAt'] ?? null));
    $observed = monitor_price_time($price['observed_at']);
    $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d');
    monitor_price_require($price === ($plan['monitor_price'] ?? null) && $price['record_id'] === $record
        && (string)($price['offer']['searchId'] ?? '') === '14304471041' && (float)$price['price'] === 132270.0
        && $price['offer']['departureDate'] === '2026-12-06' && $price['offer']['departureDate'] > $today
        && $observed <= $now && $now - $observed < 3600 * $snapshot['observationWindowHours'], 'tv1582_original_minimum_not_usable_stop');

    $before = ['max'=>$registry->versionForPublication(380, $oldVersion), 'telegram'=>$registry->publication(378)];
    foreach (['max'=>[380,$oldVersion,$maxMid], 'telegram'=>[378,18662,'147']] as $platform=>$expected) {
        $p = $before[$platform];
        monitor_price_require(is_array($p) && ($p['project_key'] ?? null) === 'anytour'
            && ($p['platform'] ?? null) === $platform && (int)($p['publication_id'] ?? 0) === $expected[0]
            && (int)($p['version_id'] ?? 0) === $expected[1] && ($p['external_message_id'] ?? null) === $expected[2]
            && ($p['snapshot']['post_url'] ?? null) === $urls[$platform] && is_string($p['snapshot']['text'] ?? null),
            'tv1582_original_publication_version_stop');
    }
    $raw = monitor_tv1582_manifest_bytes($row, $snapshot, $price, $before);
    monitor_price_require(hash_equals($manifest, hash('sha256', $raw)), 'tv1582_original_manifest_hash_stop');
    return $raw;
}
