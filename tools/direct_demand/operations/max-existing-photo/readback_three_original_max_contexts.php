<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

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
        $inputs = json_decode(<<<'PLAN'
[{"hotel_id":1111,"target_publication":4186,"target_version":19384,"target_mid":"mid.ffffc1752b045fed01a24686c5cf3b0f","target_url":"https://max.ru/anytour/AaJGhsXPOw8","source_publication":2527,"source_version":8546,"source_mid":"mid.ffffb6caf0606fed01a1ecb5c77e0727","source_url":"https://max.ru/channel_anytour/AaHstcd-Byc","name":"Club Marco Polo","source_title":"✈️ Туры в Club Marco Polo","original_form_url":"https://anytour.online/poisk-turov-tg/0ms35n7v2k/","source_hash":"89b0bb0779360817dea5825ec0073da3d5d377704cf1e2aed6c19b701952fd26","target_hash":"2d0338e6ff75c1751a4747f1c713e094ade878a68ee9b3cab0702a9e70efad23","accepted_version":19608},{"hotel_id":135442,"target_publication":3882,"target_version":17623,"target_mid":"mid.ffffc1752b045fed01a217c9934956ba","target_url":"https://max.ru/anytour/AaIXyZNJVro","source_publication":2445,"source_version":8163,"source_mid":"mid.ffffb6caf0606fed01a1ec0c0b9471cf","source_url":"https://max.ru/channel_anytour/AaHsDAuUcc8","name":"SO/ Ras Al Khaimah","source_title":"✈️ Туры в SO/ Ras Al Khaimah","original_form_url":"https://anytour.online/poisk-turov-tg/r02jq53ut8/","source_hash":"f18c0f5c2dc707a147900822cae9ea088c9effee0e3944777c4791229d155dfa","target_hash":"559308d3bf7e37d0524fe94a788c9b27c7d89d4cacdf7d87778d9e7f3e9aff1d","accepted_version":19609},{"hotel_id":1428,"target_publication":1161,"target_version":3441,"target_mid":"mid.ffffc1752b045fed01a1c04060c20915","target_url":"https://max.ru/anytour/AaHAQGDCCRU","source_publication":2426,"source_version":8144,"source_mid":"mid.ffffb6caf0606fed01a1ec0a72a31e32","source_url":"https://max.ru/channel_anytour/AaHsCnKjHjI","name":"Swandor","source_title":"✈️ Туры в Swandor Kemer","original_form_url":"https://anytour.online/poisk-turov-tg/1ei3u6h4k3/","source_hash":"c8c554ddafb56a2a2f683c10fafe4669806f6cc1639c7cf86ec9c9b40a7b63eb","target_hash":"7753dd01df7be26eb259df74a433279be844d1f3185551f696fb68b5f6e93d93","accepted_version":19610}]
PLAN, true, 16, JSON_THROW_ON_ERROR);
        $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX);
        foreach ($inputs as $plan) {
            $id = $plan['target_publication'];
            $mid = $plan['target_mid'];
            $version = $plan['accepted_version'];
            $target = $registry->publication($id);
            $resolved = ChannelPostEntryService::resolve('max', $target['start_payload'], $registry);
            $native = maxEditRead($mid, MAIN_MAX);
            $snapshot = $native['snapshot'];
            $stored = $target['snapshot'];
            $url = ChannelPostButtonTransport::buttonUrl($target);
            $label = ChannelPostButtonTransport::buttonLabel($target);
            $fingerprint = ChannelPostIncomingAdapter::contentFingerprint($snapshot, $url, $channel['bot_url']);
            maxEditNeed(($target['external_message_id'] ?? '') === $mid
                && ($target['state'] ?? '') === 'sent' && (int)($target['version_id'] ?? 0) === $version
                && ($resolved['message_id'] ?? '') === $mid && (int)($resolved['version_id'] ?? 0) === $version
                && ($stored['post_url'] ?? '') === $plan['target_url'] && maxEditUrl($mid, MAIN_MAX) === $plan['target_url']
                && ($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? null) === $plan['hotel_id']
                && ($target['receipt']['prior_version_id'] ?? null) === $plan['target_version']
                && ($target['receipt']['source_version'] ?? null) === $plan['source_version']
                && ($target['receipt']['completion_kind'] ?? '') === 'existing_max_same_hotel_context_v1'
                && ($target['receipt']['provider_writes'] ?? null) === 0, 'exact_context_readback_unconfirmed');
            maxEditNeed($fingerprint === $plan['target_hash'] && ($target['content_hash'] ?? '') === $fingerprint
                && ChannelPostIncomingAdapter::containsOnlyButton($snapshot, $url, $label)
                && ($stored['text'] ?? null) === ($snapshot['text'] ?? null)
                && ($stored['markup'] ?? []) === ($snapshot['markup'] ?? [])
                && ($stored['raw_body']['timestamp'] ?? null) === ($native['message']['timestamp'] ?? null),
                'unchanged_native_post_unconfirmed');
            $rows[]=['hotel_id'=>$plan['hotel_id'],'post_url'=>$plan['target_url'],'post_mid'=>$mid,
                'publication_id'=>$id,'version_id'=>$version,'original_content_and_button_verified'=>true];
        }
    } finally {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'verified','application_sha'=>$app,'rows'=>$rows,'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
} catch (Throwable $e) {
    $reason=$e->getMessage();
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D', $reason) ? $reason : 'native_context_verification_failed',
        'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
    exit(2);
}
