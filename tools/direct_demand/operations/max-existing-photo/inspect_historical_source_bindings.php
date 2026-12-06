<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

function safeLinks(array $snapshot): array
{
    $links = [];
    foreach ($snapshot['markup'] ?? [] as $node) {
        $url = $node['url'] ?? $node['href'] ?? '';
        if (!is_string($url) || $url === '') {
            continue;
        }
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $path = (string)($parts['path'] ?? '');
        if (!in_array($host, ['anytour.online','anytoour.ru','app.anytoour.ru'], true)
            || !preg_match('~\A/[a-zA-Z0-9_/-]{1,140}\z~D', $path)) {
            continue;
        }
        $links[$host . $path] = 'https://' . $host . $path;
    }
    return array_values($links);
}

function markDetails(array $snapshot): array
{
    $types = [];
    $links = [];
    foreach ($snapshot['markup'] ?? [] as $node) {
        $type = (string)($node['type'] ?? $node['kind'] ?? 'unknown');
        $types[$type] = ($types[$type] ?? 0) + 1;
        $reference = $node['url'] ?? $node['href'] ?? null;
        if (is_string($reference) && $reference !== '') {
            $links[] = hash('sha256', $reference);
        }
    }
    ksort($types);
    sort($links);
    return ['style_counts'=>$types,'link_hashes'=>$links,'anytour_links'=>safeLinks($snapshot)];
}

try {
    $app = 'abf9f4ad6f920a49e6b10d150f898b2166cce1ac';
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
    $history = $pdo->prepare("SELECT id,state,snapshot_json FROM post_versions WHERE publication_id=? ORDER BY version_number LIMIT 201");
    $rows = [];
    $papillon = [];
    try {
        $input = [[1111,2527,'AaHstcd-Byc'],[135442,2445,'AaHsDAuUcc8'],[1428,2426,'AaHsCnKjHjI'],[496,59,'AaF1AfZ8WV0']];
        $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, HOTEL_MAX);
        foreach ($input as [$hotel,$publication,$slug]) {
            $r = $registry->publication($publication);
            $mid = (string)($r['external_message_id'] ?? '');
            maxEditNeed(($r['state'] ?? '') === 'sent' && (int)($r['channel']['id'] ?? 0) === HOTEL_REGISTRY
                && maxEditUrl($mid,HOTEL_MAX) === 'https://max.ru/channel_anytour/' . $slug, 'source_identity_changed');
            $resolved = ChannelPostEntryService::resolve('max', $r['start_payload'], $registry);
            $native = maxEditRead($mid,HOTEL_MAX);
            $button = ChannelPostButtonTransport::buttonUrl($r);
            $label = ChannelPostButtonTransport::buttonLabel($r);
            $history->execute([$publication]);
            $versions = $history->fetchAll(PDO::FETCH_ASSOC);
            $history->closeCursor();
            maxEditNeed(count($versions) <= 200, 'source_history_limit');
            $bindings = [];
            $historicalLinks = [];
            $kind = [];
            foreach ($versions as $v) {
                $snapshot = json_decode((string)$v['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
                $meta = $snapshot['metadata'] ?? [];
                $id = (int)($meta['hotel_catalog_id'] ?? 0);
                if ($id > 0) {
                    $bindings[] = ['version'=>(int)$v['id'],'tvid'=>$id,'state'=>$v['state']];
                }
                $k = $meta['observation_kind'] ?? '';
                if (is_string($k) && preg_match('/\A[a-z0-9_]{1,70}\z/D',$k)) {
                    $kind[$k] = true;
                }
                foreach (safeLinks($snapshot) as $link) {
                    $historicalLinks[$link] = $link;
                }
            }
            $rows[] = ['hotel_id'=>$hotel,'publication_id'=>$publication,'current_version'=>(int)$r['version_id'],
                'same_source_button'=>ChannelPostIncomingAdapter::containsOnlyButton($native['snapshot'],$button,$label),
                'registry_channel_id'=>(int)($channel['id'] ?? 0),
                'button_resolves_same_mid'=>($resolved['message_id'] ?? '') === $mid,
                'current_native_hotel_id'=>(int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0),
                'history_count'=>count($versions),'historical_bindings'=>$bindings,'observation_kinds'=>array_keys($kind),
                'links_from_live_and_history'=>array_values(array_unique(array_merge(safeLinks($native['snapshot']),array_values($historicalLinks))))];
        }
        $p = $registry->publication(1366);
        maxEditNeed(($p['external_message_id'] ?? '') === 'mid.ffffc1752b045fed01a1d51e37477878'
            && (int)($p['version_id'] ?? 0) === 4376, 'papillon_version_changed');
        $live = maxEditRead($p['external_message_id'],MAIN_MAX);
        $native = $live['snapshot'];
        $stored = $p['snapshot'];
        $counts = static function (array $nodes): array {
            $quotes = $unquoted = [];
            foreach ($nodes as $node) {
                if (($node['type'] ?? '') === 'quote') {
                    $quotes[] = $node;
                    continue;
                }
                ksort($node);
                $unquoted[] = maxEditJson($node);
            }
            sort($unquoted);
            return ['quote_count'=>count($quotes),'nonquote'=>$unquoted];
        };
        $old = $counts($stored['markup'] ?? []);
        $now = $counts($native['markup'] ?? []);
        $channel = $registry->channel(MAX_PROJECT,'max',MAX_BOT,MAIN_MAX);
        $button = ChannelPostButtonTransport::buttonUrl($p);
        $label = ChannelPostButtonTransport::buttonLabel($p);
        $source = $registry->publication(438);
        $orig = maxEditRead($source['external_message_id'],HOTEL_MAX);
        $map = json_decode(file_get_contents(getcwd().'/resources/max2-common-v2/canonical-map-v1055.json'),
            true,32,JSON_THROW_ON_ERROR)['bindings_by_post_id'][438] ?? [];
        $papillon = ['same_nonquote_markup'=>$old['nonquote']===$now['nonquote'],
            'same_text'=>$stored['text']===$native['text'],'quote_count_stored'=>$old['quote_count'],'quote_count_live'=>$now['quote_count'],
            'same_photo_ids'=>maxEditPhotos($stored)===maxEditPhotos($native) && count(maxEditPhotos($native))===1,
            'same_native_timestamp'=>($stored['raw_body']['timestamp']??null)===($live['message']['timestamp']??null),
            'same_existing_button'=>ChannelPostIncomingAdapter::containsOnlyButton($native,$button,$label),
            'stored_fingerprint'=>$p['content_hash'],
            'live_fingerprint'=>ChannelPostIncomingAdapter::contentFingerprint($native,$button,(string)$channel['bot_url']),
            'stored_recalculated'=>ChannelPostIncomingAdapter::contentFingerprint($stored,$button,(string)$channel['bot_url']),
            'source_version'=>(int)$source['version_id'],
            'source_unchanged_id'=>($source['external_message_id']??'')==='mid.ffffb6caf0606fed01a1a9bbc857077d',
            'canonical_hotel_id'=>(int)($map['hotel_id']??0),
            'canonical_source_url'=>$map['post_url']??null,
            'source_title_verified'=>mb_stripos(mb_substr((string)$orig['snapshot']['text'],0,330),'Papillon Zeugma')!==false];
    } finally {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'diagnosed','application_sha'=>$app,'rows'=>$rows,'papillon'=>$papillon,
        'provider_writes'=>0,'db_writes'=>0,'new_posts'=>0]), "\n";
} catch (Throwable $e) {
    $reason=$e->getMessage();
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D',$reason) ? $reason : 'source_history_read_failed',
        'provider_writes'=>0,'db_writes'=>0,'new_posts'=>0]), "\n";
    exit(2);
}
