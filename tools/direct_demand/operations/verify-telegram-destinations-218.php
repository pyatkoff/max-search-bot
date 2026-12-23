<?php
declare(strict_types=1);
// CLI, read-only. Registry and public destination comparison. No Telegram API.
if (PHP_SAPI !== 'cli') exit(1);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const RELEASE = 'a21695dbe7449a5042a558f8f9c22fd4bbcd97b5';
const SCOPE_SHA256 = '9e31e581684b618d9309a4da2cb68561590528651c3de87f58bdd320b5df4376';
const SCOPE_B64 = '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';
const CHANNELS = [6 => ['anytour','-1001845835645'], 10 => ['any_toour','-1002262666616']];
const GROUPS = ['fastfill279'=>279, 'wrong_id8'=>8, 'step3_227'=>227, 'wave1_20'=>20, 'xml12'=>12];
const TG_ROUTES = '4885049294f053f92e7d29f9f0934d043a5bee65656bdc8dc0b3ba602bd2c473';

function demand(bool $test): void
{
    if (!$test) throw new RuntimeException('check failed');
}

function pinnedCheckout(): void
{
    demand(getcwd() === APP && realpath(APP) === APP);
    $lines = [];
    exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD 2>/dev/null', $lines, $code);
    demand($code === 0 && $lines === [RELEASE]);
    exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no 2>/dev/null', $lines, $code);
    demand($code === 0 && $lines === [RELEASE]);
    demand(hash_file('sha256',APP.'/services/ChannelPostButtonTransport.php')==='a0174c29c9e1b074aca1a6eb66663e05a8fea889f8f97221da0da1cb629f0719');
    demand(hash_file('sha256',APP.'/integrations/ChannelPostApiTransport.php')==='3c2731cabf3b86f358dda5dd4b9f5361e32fe2801367c1011783ff442327e006');
    demand(hash_file('sha256',APP.'/integrations/ChannelPostIncomingAdapter.php')==='12de634dafcd1219629124ad828566ad51ce4c4ad81143ea36fb8fc742c4543d');
    demand(hash_file('sha256',APP.'/services/MaxTlsConfig.php')==='2298589ba344b679824cb583d31b10d069eebd39d428968a33b7f576cd4dd1c9');
    demand(hash_file('sha256',APP.'/services/ChannelPostTelegramAlbum.php')==='be5bf6bcaa86908c375640df415da3267a200768434484cef8e267b3aeaf322a');
    demand(hash_file('sha256',APP.'/services/HotelOfferFeed.php')==='a49fb70b1f71112387fd5fdcb54aec89a89384b37590751032f1d526e3d6429f');
    demand(hash_file('sha256',APP.'/services/PromotedHotelPriceWriter.php')==='569eef9195381dcbdbad3355db64922696687ead650d4cb1b0e96028c12c0e80');
    $db = APP.'/services/ConversationDb.php';
    demand(realpath($db) === $db && hash_file('sha256', $db) === '8a3c8ef5625aaa24294ba5b9799613920a51a0355c431d0d629662b887652fe1');
}

function routes(string $xml): array
{
    demand(strlen($xml) <= 4000000 && !preg_match('~<!\s*(?:DOCTYPE|ENTITY)\b~i', $xml));
    $doc = new DOMDocument();
    demand($doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && !$doc->doctype);
    $xpath = new DOMXPath($doc);
    $map = [];
    foreach ($xpath->query('/yml_catalog/shop/offers/offer') as $node) {
        $key = $node->getAttribute('id');
        if (str_starts_with($key, 'max_')) continue;
        $links = $xpath->query('./url', $node);
        demand(!isset($map[$key]) && preg_match('~^tg_[1-9][0-9]*$~D', $key) === 1 && $links->length === 1);
        $map[$key] = $links->item(0)->textContent;
    }
    ksort($map, SORT_STRING);
    $bytes = '';
    foreach ($map as $key => $url) $bytes .= $key."\t".$url."\n";
    demand(count($map) === 1589 && hash('sha256', $bytes) === TG_ROUTES);
    return $map;
}

function readRoutes(): array
{
    $previous = null;
    foreach (['telegram', 'all'] as $name) {
        $file = APP.'/feed/hotel-posts-'.$name.'.xml';
        demand(is_file($file) && realpath($file) === $file);
        $map = routes(file_get_contents($file, false, null, 0, 4000001));
        demand($previous === null || $previous === $map);
        $previous = $map;
    }
    return $previous;
}

function embeddedButton(array $snapshot, string $url): bool
{
    foreach (['keyboard','reply_markup','inline_keyboard','attachments'] as $name) {
        $value = $snapshot[$name] ?? [];
        if (!is_array($value)) continue;
        foreach (new RecursiveIteratorIterator(new RecursiveArrayIterator($value)) as $part) {
            if ($part === $url) return true;
        }
    }
    return false;
}

function typedIds(array $metadata): array
{
    $ids = [];
    foreach (['hotel_catalog_id', 'tourvisor_hotel_id', 'tourvisor_id'] as $key) {
        $value = $metadata[$key] ?? null;
        if ($value === null) continue;
        if (!(is_int($value) || is_string($value)) || !preg_match('/^[1-9][0-9]{0,8}$/D', (string)$value)) return [-1];
        $ids[(int)$value] = true;
    }
    return array_keys($ids);
}

function classify546(array $expect, array $records): string
{
    if ($expect['group'] === 'wrong_id8') return 'hold_wrong_id';
    if (!$records) return 'missing';
    if (count($records) !== 1) return 'duplicate';
    $p = $records[0];
    if ((int)$p['post_channel_id'] !== $expect['cid'] || (string)$p['external_message_id'] !== (string)$expect['mid']
        || ($expect['publication'] !== null && (int)$p['publication_id'] !== $expect['publication'])) return 'publication_conflict';
    if ($p['state'] !== 'sent' || (int)$p['busy'] !== 0) return 'pending_or_claimed';
    if (!(int)$p['channel_active'] || !(int)$p['source_active'] || (int)$p['source_id'] !== (int)$p['channel_source']
        || $p['source_key'] !== 'tg_anytour_msk' || $p['bot_key'] !== 'anyru_bot'
        || $p['bot_url'] !== 'https://t.me/anyru_bot') return 'source_or_channel_hold';
    $s=json_decode($p['snapshot_json'], true, 64);
    if (!is_array($s) || ($s['post_url'] ?? null) !== $expect['url']) return 'url_conflict';
    $m = $s['metadata'] ?? [];
    if (!is_array($m)) return 'identity_conflict';
    $ids = typedIds($m);
    if ($ids && $ids !== [$expect['tv']]) return 'identity_conflict';
    $small = $expect['group'] === 'fastfill279';
    if (isset($m['logical_id']) && preg_match('/^commercial-(?:main-)?hotel-([1-9][0-9]*)-v[1-9][0-9]*$/D',
            (string)$m['logical_id'], $match) && (int)$match[1] !== $expect['tv']) return 'logical_conflict';
    if (!$small && !$ids) return 'unproven_tvid';
    if ($expect['version'] && $expect['version'] !== (int)$p['version_id']) return 'version_changed';
    $text = $s['text'] ?? null;
    if (!is_string($text) || trim($text)==='') return 'missing_caption';
    if ($small && hash('sha256', $text) !== $expect['text']) return 'caption_changed';
    $media = $s['attachments'] ?? [];
    if (!is_array($media) || count($media) !== 1 || ($media[0]['provider'] ?? null) !== 'telegram'
        || ($media[0]['type'] ?? null) !== 'image' || !is_string($media[0]['file_unique_id'] ?? null)
        || $media[0]['file_unique_id'] === '') return 'media_hold';
    $token = $p['start_payload'];
    if (!is_string($token) || !preg_match('/^p_[A-Za-z0-9_-]{24}$/D', $token)) return 'context_hold';
    $button = 'https://t.me/anyru_bot?start='.$token;
    if ($small && hash('sha256', $button) !== $expect['button']) return 'button_changed';
    if (!embeddedButton($s, $button)) {
        $receipt = json_decode($p['receipt_json'] ?? '', true, 64);
        if (!is_array($receipt) || (($receipt['button_verified'] ?? false) !== true
            && ($receipt['public_readback_verified'] ?? false) !== true)) return 'button_unverified';
    }
    if (preg_match('/Цена найдена мониторингом|^\s*💰|[0-9][0-9 \x{00a0}\x{202f}]*₽/mu', $text)) return 'check_existing_price_journal';
    return $small ? 'historical_match_needs_editor_check' : 'registry_match_needs_editor_check';
}

function registryRows(PDO $pdo, array $scope): array
{
    demand($pdo->inTransaction());
    $records = [];
    foreach (CHANNELS as $cid => [$channel,$provider]) {
        $mids = [];
        foreach ($scope as $row) if ($row['cid'] === $cid) $mids[(string)$row['mid']] = $row['tv'];
        if (!$mids)continue;
        $marks = implode(',', array_fill(0, count($mids), '?'));
        $sql = "SELECT pp.id AS publication_id, pp.post_channel_id, pp.external_message_id, pp.start_payload, pp.source_id,
           pc.config_version,pc.canonical_bot_username,pc.button_text,pc.channel_id,pc.platform,pc.source_id AS channel_source, pc.bot_key, pc.bot_url, pc.is_enabled AS channel_active,
           s.is_active AS source_active, s.source_key, v.id AS version_id, v.state, v.snapshot_json, v.receipt_json,
           EXISTS(SELECT 1 FROM post_versions h WHERE h.publication_id=pp.id AND
              (h.state IN ('claimed','write_started','unknown') OR h.claim_token IS NOT NULL OR h.claimed_at IS NOT NULL)) AS busy
           FROM post_publications pp JOIN post_channels pc ON pc.id=pp.post_channel_id
           JOIN projects pr ON pr.id=pc.project_id JOIN conversation_sources s ON s.id=pc.source_id AND s.project_id=pc.project_id
           JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
           WHERE pr.project_key='anytour' AND pc.platform='telegram' AND pc.id=? AND pc.channel_id=?
           AND pp.external_message_id IN ($marks) LIMIT 600";
        $st = $pdo->prepare($sql);
        $st->execute([$cid, $provider, ...array_map('strval', array_keys($mids))]);
        $n=0;
        while ($p = $st->fetch(PDO::FETCH_ASSOC)) {
            demand(++$n < 600 && isset($mids[$p['external_message_id']]));
            $records[$mids[$p['external_message_id']]][] = $p;
        }
        $st->closeCursor();
    }
    return $records;
}

function checkRoutes():array {
    pinnedCheckout();
    $routes=readRoutes();
    $cfg=APP.'/config.php';
    demand(is_file($cfg) && realpath($cfg)===$cfg && extension_loaded('mbstring'));
    require $cfg;
    require_once APP.'/services/ConversationDb.php';
    $pdo=ConversationDb::connection();
    demand($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' && !$pdo->inTransaction());
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $raw=gzdecode(base64_decode(SCOPE_B64,true),64000);
    demand(is_string($raw)&&hash('sha256',$raw)===SCOPE_SHA256);
    $sets=$taken=$out=[];
    foreach(json_decode($raw,true,6,JSON_THROW_ON_ERROR) as [$tv,$cid,$mid,$group,$publication,$text,$button]){
        $version=null;
        $url='https://t.me/'.CHANNELS[$cid][0].'/'.$mid;
        demand(!isset($taken[$url]) && !isset($sets[$group][$tv]));
        demand(isset($routes['tg_'.$tv]) && (in_array($group,['alternative','original'],true)
            ? !in_array($url,$routes,true) : $routes['tg_'.$tv]===$url));
        $taken[$url]=true;
        $sets[$group][$tv]=compact('tv','cid','mid','group','url','publication','version','text','button');
    }
    demand(count($taken)===230);
    $pdo->beginTransaction();
    try {
        $at=gmdate(DATE_ATOM);
        foreach ($sets as $group=>$scope){
            $records=registryRows($pdo,$scope);
            $n=$bind=[];
            $same=$keys=$ids=0;
            foreach($scope as $tv=>$s){
                $row=$records[$tv]??[];
                $status=classify546($s,$row);
                $n[$status]=($n[$status]??0)+1;
                if(count($row)!==1)continue;
                $p=$row[0];$v=json_decode($p['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
                $same+=(int)($s['text']!==null&&is_string($v['text']??null)&&hash('sha256',$v['text'])===$s['text']);
                $keys+=(int)($s['button']!==null&&hash('sha256','https://t.me/anyru_bot?start='.$p['start_payload'])===$s['button']);
                $ids+=(int)(typedIds($v['metadata']??[])===[$tv]);
                $bind[$tv]=hash('sha256',json_encode([$s['url'],(int)$p['publication_id'],(int)$p['version_id'],
                    (int)$p['config_version'],$p['source_key'],(int)$p['source_id'],$p['snapshot_json'],$p['receipt_json'],
                    hash('sha256',$p['start_payload'])],JSON_THROW_ON_ERROR));
            }
            ksort($bind,SORT_NUMERIC);$bytes='';
            foreach ($bind as $tv=>$hash)$bytes.=$tv."\t".$hash."\n";
            $out[$group]=['states'=>$n,'text'=>$same,'buttons'=>$keys,'identities'=>$ids,'bound'=>count($bind),
                'registry_digest'=>hash('sha256',$bytes)];
        }
    } finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
    pinnedCheckout();
    demand(readRoutes()===$routes);
    return ['app'=>RELEASE,'scope_sha256'=>SCOPE_SHA256,'observed_at'=>$at,'groups'=>$out,
        'production_writes'=>0,'provider_calls'=>0,'write_authority'=>false];
}
// CLI entrypoint
ob_start();
try {
    demand(($argc ?? 0) === 1);
    $report = checkRoutes();
    demand(ob_get_length() === 0);
} catch (Throwable $e) {
    while (ob_get_level()) ob_end_clean();
    fwrite(STDERR,"TG_DESTINATION_READ_STOP\n");
    exit(1);
}
ob_end_clean();
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
