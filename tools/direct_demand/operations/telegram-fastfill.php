<?php
declare(strict_types=1);

/** Telegram /s/ HTML. A bot receipt or a text-only embed cannot replace the button check. */
final class TelegramFastfillPublic
{
    private static function check(bool $ok): void
    {
        if (!$ok) throw new RuntimeException('fastfill_public_mismatch');
    }

    private static function units(string $s): int
    {
        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** Parse actual Telegram formatting. The <i class="emoji"><b>…</b></i> wrappers carry no style. */
    private static function append(DOMNode $node, string &$text, array &$entities, bool $inside = false): void
    {
        if ($node instanceof DOMText) {
            $text .= $node->data;
            return;
        }
        self::check($node instanceof DOMElement);
        $tag = $node->tagName;
        if ($tag === 'br') {
            $text .= "\n";
            return;
        }
        if ($tag === 'i' && $node->getAttribute('class') === 'emoji') {
            $child = $node->firstChild;
            self::check($node->childNodes->length === 1 && $child instanceof DOMElement
                && $child->tagName === 'b' && $child->childNodes->length === 1 && $child->firstChild instanceof DOMText
                && preg_match('/\A(?:\p{Extended_Pictographic}|\p{Regional_Indicator})[\p{Extended_Pictographic}\p{Regional_Indicator}\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}]*\z/uD', $child->textContent) === 1);
            $text .= $child->textContent;
            return;
        }
        self::check(!$inside && in_array($tag, ['b', 'strong', 'a'], true));
        $offset = self::units($text);
        foreach ($node->childNodes as $child) self::append($child, $text, $entities, true);
        $length = self::units($text) - $offset;
        self::check($length > 0);
        $entity = ['type'=>$tag === 'a' ? 'text_link' : 'bold','offset'=>$offset,'length'=>$length];
        if ($tag === 'a') $entity['url'] = $node->getAttribute('href');
        $entities[] = $entity;
    }

    public static function read(string $html, string $mid, string $url, string $label): array
    {
        self::check(strlen($html) <= 4000000 && preg_match('/^[1-9][0-9]{0,9}$/D', $mid) === 1
            && preg_match('~^https://t\.me/anyru_bot\?start=p_[A-Za-z0-9_-]{24}$~D', $url) === 1
            && $label === '✈️ Узнать стоимость тура' && mb_check_encoding($html, 'UTF-8'));
        $doc = new DOMDocument();
        self::check(@$doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($doc);
        $posts = $xpath->query('//*[@data-post="any_toour/'.$mid.'"]');
        self::check($posts->length === 1);
        $root = $posts->item(0);
        $one = static function (string $name) use ($xpath, $root): DOMElement {
            $nodes = $xpath->query('.//*[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_'.$name.' ")]', $root);
            self::check($nodes->length === 1 && $nodes->item(0) instanceof DOMElement);
            return $nodes->item(0);
        };
        $button = $one('inline_button');
        self::check($button->tagName === 'a' && $button->getAttribute('href') === $url
            && trim($button->textContent) === $label);
        $photo = $one('photo_wrap');
        self::check($photo->tagName === 'a' && $photo->getAttribute('href') === 'https://t.me/any_toour/'.$mid
            && preg_match('~(?:^|\s)([0-9]{5,22}) [0-9]+_[0-9]+(?:$|\s)~D', $photo->getAttribute('class'), $m) === 1);
        return self::caption($one('text')) + ['photo'=>$m[1]];
    }

    public static function caption(DOMElement $node): array
    {
        $text = '';
        $entities = [];
        foreach ($node->childNodes as $child) self::append($child, $text, $entities);
        self::check($text !== '' && self::units($text) <= 1024);
        return ['caption'=>$text, 'caption_entities'=>$entities];
    }
}

/** Pure registry compatibility check. An ok result does not authorize an edit. */
const TG279_STATUS = ['ok','verified_receipt_only','version_changed','identity','unavailable','channel','owner','caption','terms','markup','photo','button','raw'];
function tg279Read(array $spec, array $row): string
{
    $tv=$spec['tv']??null;
    $mid=$spec['mid']??null;
    if (($spec['group']??null)!=='fastfill279' || ($spec['cid']??null)!==10
        || !is_int($tv) || $tv<1 || !is_int($mid) || $mid<1
        || ($spec['url']??null)!=='https://t.me/any_toour/'.$mid
        || (string)($row['post_channel_id']??'')!=='10'
        || (string)($row['external_message_id']??'')!==(string)$mid
        || (string)($row['publication_id']??'')!==(string)($spec['publication']??-1)
        || (int)($spec['publication']??0)<1 || (int)($spec['version']??0)<1) return 'identity';
    if ((string)($row['version_id']??'')!==(string)$spec['version']) return 'version_changed';
    if (($row['state']??null)!=='sent' || (string)($row['busy']??'')!=='0') return 'unavailable';
    if ((string)($row['channel_active']??'')!=='1' || (string)($row['source_active']??'')!=='1'
        || (string)($row['config_version']??'')!=='2' || (int)($row['source_id']??0)<1
        || (string)($row['channel_source']??'')!==(string)$row['source_id']
        || ($row['source_key']??null)!=='tg_anytour_msk' || ($row['bot_key']??null)!=='anyru_bot'
        || ($row['bot_url']??null)!=='https://t.me/anyru_bot') return 'channel';
    $label='✈️ Узнать стоимость тура';
    if (($row['button_text']??null)!==$label || ($row['canonical_bot_username']??null)!=='anyru_bot'
        || ($row['platform']??null)!=='telegram' || (string)($row['channel_id']??'')!=='-1002262666616') return 'channel';
    $s=json_decode((string)($row['snapshot_json']??''),true,64);
    $meta=$s['metadata']??null;
    if (!is_array($s) || !is_array($meta) || ($s['post_url']??null)!==$spec['url']
        || (isset($meta['actual_message_id']) && (string)$meta['actual_message_id']!==(string)$mid)
        || (isset($meta['logical_id']) && $meta['logical_id']!=="commercial-hotel-$tv-v1")) return 'identity';
    foreach (['tourvisor_hotel_id','tourvisor_id','hotel_catalog_id'] as $name)
        if (isset($meta[$name]) && !in_array($meta[$name],[$tv,(string)$tv],true)) return 'identity';
    $receipt=json_decode((string)($row['receipt_json']??''),true,64);
    if (isset($receipt['repair_kind']) || isset($receipt['publisher_username']) || isset($meta['publisher_username'])) return 'owner';
    $text=$s['text']??null;
    if (!is_string($text) || trim($text)==='' || hash('sha256',$text)!==($spec['text']??null)) return 'caption';
    if (isset($meta['monitor_price_record_id']) || preg_match('/Цена найдена мониторингом|💰|₽/u',$text)!==0) return 'terms';
    if (($s['format']??null)!=='native' || ($meta['capability']??null)!=='supported'
        || ($meta['media_group_id']??'')!=='') return 'unavailable';
    $entities=$s['markup']??null;
    if ($entities!==[]) {
        if (!is_array($entities) || !array_is_list($entities) || count($entities)!==1 || !is_array($entities[0])) return 'markup';
        $heading=$entities[0];
        ksort($heading,SORT_STRING);
        $title=explode("\n",$text,2)[0];
        $len=preg_match_all('/./us',$title)+preg_match_all('/[\x{10000}-\x{10FFFF}]/u',$title);
        if ($len<1 || $heading!==['length'=>$len,'offset'=>0,'type'=>'bold']) return 'markup';
    }
    $media=$s['attachments']??null;
    if (!is_array($media) || count($media)!==1 || ($media[0]['provider']??null)!=='telegram'
        || ($media[0]['type']??null)!=='image' || !is_string($media[0]['file_unique_id']??null)
        || $media[0]['file_unique_id']==='') return 'photo';
    $token=$row['start_payload']??null;
    if (!is_string($token) || preg_match('/^p_[A-Za-z0-9_-]{24}$/D',$token)!==1) return 'button';
    $url='https://t.me/anyru_bot?start='.$token;
    $buttons=$s['keyboard']??null;
    if (hash('sha256',$url)!==($spec['button']??null)) return 'button';
    // The historical commercial sender captured the media response before attaching the keyboard.
    // Even a confirmed keyboard receipt must be verified publicly on the current message.
    $separate=$buttons===[] && ($meta['observation_kind']??null)==='provider_send_response'
        && ($receipt['button_verified']??null)===true
        && (($receipt['content_preserved']??null)===true || ($receipt['verified']??null)===true);
    if (!$separate && (!is_array($buttons) || count($buttons)!==1
        || !is_array($buttons[0]??null) || count($buttons[0])!==1 || !is_array($buttons[0][0]??null)
        || count($buttons[0][0])!==2 || ($buttons[0][0]['text']??null)!==$label || ($buttons[0][0]['url']??null)!==$url)) return 'button';
    $raw=$s['raw_body']??null;
    if (!is_array($raw) || ($raw['caption']??null)!==$text || ($raw['caption_entities']??[])!==$entities
        || ($raw['reply_markup']['inline_keyboard']??[])!==$buttons
        || (string)($raw['message_id']??'')!==(string)$mid || (string)($raw['chat']['id']??'')!=='-1002262666616'
        || ($raw['chat']['username']??null)!=='any_toour' || ($raw['chat']['type']??null)!=='channel'
        || isset($raw['media_group_id']) || isset($raw['forward_origin']) || isset($raw['via_bot'])) return 'raw';
    if (!is_array($raw['photo']??null) || !in_array($media[0]['file_unique_id'],array_column($raw['photo'],'file_unique_id'),true)) return 'photo';
    return $separate?'verified_receipt_only':'ok';
}

/**
 * @any_toour. No transport, storage, bootstrap or publication fallback.
 * Requires tg279Read and TelegramFastfillPublic. Input scope is the immutable
 * registry546 scope, obtained only after its complete manifest validation.
 * Caller checks the complete first registry_digest before accepting baselines.
 * These nine public bodies match the registry text_digest across the full 279
 * on December 23 (c9a99b613a29ef9bf2e9934b027a32c23e0af32eec7218c9c5e7b69dffea365c).
 */
const TG279_CURRENT_TEXT = [
    772=>'bc5c8b205f6bd10a984dd54058a251fb4fd47078b2d779825fae299803a2cc78',
    2822=>'6c0626519d4860d767688263c3d6d98e66012e89ce6314109ee11c30de5516b9',
    4355=>'12a0759368b0376b759e9ee1a300a2560c839c9248279799c66a11b494d60aa2',
    7899=>'bc3eeab6e5165dac197827dd3a01701886b77a34efc56146c7c6e2cc788b7eb2',
    8033=>'ff8f9a62a490f402da41d4e252068cbfbe69c5c304db15c523b8239a12564dfe',
    78929=>'00317e841d4f27afdeabb5bd8cde96d8a581ac869af0195b265cf2024496b31d',
    129941=>'992a60a2e92d3215d9dc795a8bb045347f81d48c2cc7677611f7166367a938bb',
    134103=>'5054132e393a07fcb26618caeb6ba0592bf382473aaa6d84b0c858992a7dab2a',
    159358=>'f1ca60adaa3c6f1cb18119d9159d2eed6ac1683634f34e54c15bf6991f1ab209',
];

function tg279Need(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException('tg279_'.$reason);
}

function tg279Units(string $text): int
{
    return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
}

function tg279Hash(array $value): string
{
    return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));
}

function tg279Epoch(string $iso): int
{
    $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $iso, new DateTimeZone('UTC'));
    tg279Need($time !== false && $time->format('Y-m-d\TH:i:s\Z') === $iso, 'clock');
    return $time->getTimestamp();
}

/** Single offer from a validated hotel-1589-v1 export. Never infer freshness from raw supplier time. */
function tg279Price(int $tv, array $o, string $generatedAt, int $now): array
{
    $generated = tg279Epoch($generatedAt);
    $expires = tg279Epoch($o['expiresAt'] ?? '');
    $age = $o['ageSecondsAtExport'] ?? null;
    tg279Need($generated >= $now-120 && $generated <= $now+60 && is_int($age) && $age >= 0
        && $age < 129600 && $expires > max($generated, $now) && $expires-$generated <= min(900,129600-$age), 'stale');
    foreach (['tourvisorHotelId'=>$tv,'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB',
        'source'=>'scheduled_monitor','priceKind'=>'listing_observation','currentPriceVerified'=>false,
        'fullPackagePriceVerified'=>false,'fuelIncluded'=>null,'availabilityVerified'=>false] as $k=>$v) {
        tg279Need(array_key_exists($k,$o) && $o[$k] === $v, 'source');
    }
    $identity = [];
    foreach (['tourvisorHotelId','tourId','searchId','observationId','departureId','countryId','departureDate',
        'nights','adults','childrenCount','mealId','roomId','roomType','operatorId','price','fuelCharge',
        'currency','observedAtRaw','source','priceKind'] as $name) {
        tg279Need(array_key_exists($name,$o), 'record');
        $identity[$name]=$o[$name];
    }
    $record = hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    tg279Need(($o['recordId']??null)===$record && is_string($o['tourId']) && trim($o['tourId'])!=='', 'record');
    $price=$o['price']; $date=$o['departureDate']; $n=$o['nights']; $room=$o['roomType'];
    $local = static fn(int $t): DateTimeImmutable => (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Europe/Moscow'));
    $day=$local($now);
    $meals=[2=>'Без питания',3=>'Завтраки',4=>'Завтрак и ужин',5=>'Полный пансион',7=>'Всё включено',9=>'Ультра всё включено'];
    tg279Need((is_int($price) || is_float($price)) && $price > 0 && $price < 1000000000
        && abs($price*100-round($price*100)) < 0.00001
        && is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$ymd)===1
        && checkdate((int)$ymd[2],(int)$ymd[3],(int)$ymd[1]) && $date>$day->format('Y-m-d')
        && $date<=$day->modify('first day of this month')->modify('+12 months -1 day')->format('Y-m-d')
        && is_int($n) && $n>=5 && $n<=14 && is_int($o['mealId']) && isset($meals[$o['mealId']])
        && is_string($room) && trim($room)!==''
        && preg_match('~[\p{C}\p{Zl}\p{Zp}]|💰|₽|Цена найдена мониторингом|Вылет из Москвы|Стоимость и наличие могут измениться~u',$room)===0,'terms');
    $amount='От '.rtrim(rtrim(number_format($price,2,',',' '),'0'),',').' ₽';
    $date=implode('.',array_reverse(explode('-',$date)));
    $seen=$local($generated-$age)->format('d.m.Y, H:i');
    $block="💰 $amount за двоих\n✈️ Вылет из Москвы $date · $n ночей\n👥 2 взрослых\n🛏 $room\n🍽 ".$meals[$o['mealId']]
        ."\nЦена найдена мониторингом $seen МСК. Стоимость и наличие могут измениться.";
    return ['record_id'=>$record,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$generated-$age),'expires_at'=>$o['expiresAt'],
        'block'=>$block,'amount'=>$amount];
}

/** Keep the room verbatim. A single terminal "#" after a room name is plain
 * text before the meal line. "#nrf" and any non-final "#" remain blocked. */
function tg279PlainRoom(string $room): void
{
    tg279Need(preg_match('~@|#(?!\z)|^\s*#|(?:^|\s)(?:/|\$)[A-Za-z0-9_]+|(?:https?://|www\.)|[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}\b|\d(?:[ ()+-]*\d){6}~iu',$room)===0,'automatic_room_markup');
}

/** Object key order can differ between Telegram and PHP. Never coerce offset, length or URL. */
function tg279Canonical(array $list): array
{
    tg279Need(array_is_list($list), 'markup');
    foreach ($list as &$x) {
        tg279Need(is_array($x),'markup');
        ksort($x,SORT_STRING);
    }
    return $list;
}

function tg279Event(int $tv, string $record, int $mid): string
{
    return 'commercial-monitor-price-h'.$tv.'-'.$record.':telegram:'.$mid;
}

/** A return to a historical record is a new edit of the current immutable
 * publication version. Re-reading that same transition keeps the same event. */
function tg279TransitionEvent(int $tv,string $record,int $mid,int $publication,int $from):string
{
    return 'fastfill-v2:'.$publication.':'.$from.':'.$tv.':'.$mid.':'.$record;
}

/** Legacy receipts lack event_from_version. Never downgrade a typed receipt. */
function tg279ReceiptEvent(array $spec,array $receipt,array $metadata):bool
{
    $tv=$spec['tv'];$mid=$spec['mid'];$record=$receipt['record_id'];
    $event=$metadata['source_event_id']??null;
    if(!array_key_exists('event_from_version',$receipt))return $event===tg279Event($tv,$record,$mid);
    $from=$receipt['event_from_version'];
    return is_int($from) && $from>=$spec['version'] && $from<$receipt['version_id']
        && $event===tg279TransitionEvent($tv,$record,$mid,$spec['publication'],$from);
}

function tg279Source(array $spec, array $row, string $photo): string
{
    return tg279Hash([$spec['tv'],$spec['url'],(int)$row['publication_id'],(int)$row['version_id'],
        (int)$row['config_version'],$row['source_key'],(int)$row['source_id'],$row['snapshot_json'],
        $row['receipt_json'],hash('sha256',$row['start_payload']),$photo]);
}

/** A registered withdrawal is a distinct, exact blank version. Keep the old
 * record identity only to prevent reusing it as a new observation. */
function tgAdBlank(array $s,array $row,array $r):bool
{
    $snapshot=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $meta=$snapshot['metadata']??[];
    $id=$s['tv'];$v=(int)$row['version_id'];$pub=(int)$row['publication_id'];
    $hash=static fn($x)=>is_string($x)&&preg_match('/^[a-f0-9]{64}$/D',$x)===1;
    return ($r['state']??null)==='withdrawn' && ($r['platform']??null)==='telegram'
        && ($r['tv']??null)===$id && ($r['mid']??null)===$s['mid'] && ($r['url']??null)===$s['url']
        && ($r['publication_id']??null)===$pub && ($r['new_version']??null)===$v
        && is_int($r['version']??null) && $r['version']>0 && $r['version']<$v
        && is_int($r['at']??null) && $r['at']>0 && $hash($r['record_id']??null)
        && is_string($r['observed_at']??null) && tg279Epoch($r['observed_at'])+129600<=intdiv($r['at'],1000)
        && $hash($r['plan_hash']??null) && $hash($r['previous_proof']??null) && $hash($r['pair_hash']??null)
        && ($r['blank_snapshot']??null)===tg279Hash([$row['snapshot_json'],$row['receipt_json']])
        && ($snapshot['post_url']??null)===$s['url'] && is_string($snapshot['text']??null)
        && hash('sha256',$snapshot['text'])===($s['base']??$s['text'])
        && ($r['next_hash']??null)===hash('sha256',$snapshot['text'])
        && !isset($meta['monitor_price_record_id']) && !isset($meta['monitor_price_basis'])
        && !isset($meta['monitor_price_observed_at_relative']) && !isset($meta['promoted_price_observed_at'])
        && (isset($r['observed_event'])
            ? $s['cid']===6 && tg259ObservedPrior($row,$meta,$r)
            : ($meta['observation_kind']??null)==='authorized_admin_content_edit'
              && ($meta['source_event_id']??null)==='withdraw-ad-v1:'.$id.':'.$r['version'].':'.$r['record_id']);
}

/**
 * Verify the visible version, exact markup and current context. Only an independently
 * confirmed journal entry permits removal of its exact old suffix before tg279Read.
 */
function tg279Current(array $spec, array $row, ?array $prior=null): array
{
    $tv=$spec['tv']; $mid=$spec['mid']; $version=(int)$row['version_id'];
    $url='https://t.me/anyru_bot?start='.$row['start_payload'];
    $snap=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $receipt=json_decode($row['receipt_json'],true,64,JSON_THROW_ON_ERROR);
    $meta=$snap['metadata']??null;
    tg279Need(is_array($meta) && is_array($receipt) && (isset($meta['tourvisor_hotel_id']) || isset($meta['tourvisor_id']) || isset($meta['hotel_catalog_id']))
        && empty($row['claim_token']) && empty($row['claimed_at'])
        && !isset($snap['raw_body']['show_caption_above_media']) && !isset($snap['raw_body']['has_media_spoiler']),'context');
    $public=TelegramFastfillPublic::read($row['public_html']??'',(string)$mid,$url,$row['button_text']);
    $text=$snap['text']??null; $markup=$snap['markup']??null;
    tg279Need($public['caption']===$text && ($snap['raw_body']['caption']??null)===$text && is_array($markup)
        && ($snap['raw_body']['caption_entities']??[])===$markup
        && tg279Canonical($public['caption_entities'])===tg279Canonical($markup),'public_caption');
    $sourceHash=tg279Source($spec,$row,$public['photo']);
    $base=$text; $heading=$markup;
    $changed=isset(TG279_CURRENT_TEXT[$tv]);
    if ($changed) {
        tg279Need($version>$spec['version'],'correction_version');
        $spec['text']=TG279_CURRENT_TEXT[$tv];
        if($prior===null)$spec['version']=$version;
    }
    if (($prior['state']??null)==='withdrawn') {
        tg279Need(tgAdBlank($spec,$row,$prior) && $prior['source_hash']===$sourceHash,'withdrawn_version');
        $spec['version']=$version;
    } elseif ($prior!==null) {
        tg279Need(($prior['state']??null)==='confirmed' && ($prior['source_hash']??null)===$sourceHash
            && ($prior['version_id']??null)===$version && ($prior['publication_id']??null)===$spec['publication']
            && ($prior['tv']??null)===$tv && ($prior['mid']??null)===$mid
            && ($meta['observation_kind']??null)==='authorized_admin_content_edit'
            && ($meta['monitor_price_basis']??null)==='scheduled_monitor_result'
            && ($meta['monitor_price_record_id']??null)===$prior['record_id']
            && ($meta['monitor_price_observed_at_relative']??null)===$prior['observed_at']
            && tg279ReceiptEvent($spec,$prior,$meta),'prior');
        $parts=explode("\n\n💰 ",$text);
        tg279Need(count($parts)===2 && count(explode("\n",$parts[1]))===6 && preg_match('/^(От [0-9 ,]+ ₽) за двоих\n/u',$parts[1],$m)===1,'old_price');
        $base=$parts[0];
        $link=array_pop($heading);
        tg279Need(tg279Canonical([$link])===tg279Canonical([['type'=>'text_link','url'=>$url,
            'offset'=>tg279Units($base."\n\n💰 "),'length'=>tg279Units($m[1])]]),'old_link');
        // Validate the editorial prefix and original channel guards with the same reader.
        $snap['text']=$snap['raw_body']['caption']=$base;
        $snap['markup']=$snap['raw_body']['caption_entities']=$heading;
        unset($snap['metadata']['monitor_price_record_id']);
        $row['snapshot_json']=json_encode($snap,JSON_THROW_ON_ERROR);
        $spec['version']=$version;
    } else {
        tg279Need(!isset($meta['monitor_price_basis']) && !isset($meta['monitor_price_observed_at_relative']),'unexpected_prior');
    }
    $status=tg279Read($spec,$row);
    tg279Need($status==='ok' || (!$changed && $prior===null && $status==='verified_receipt_only'),$status);
    return ['base'=>$base,'caption'=>$text,'heading'=>$heading,'url'=>$url,'source_hash'=>$sourceHash,'version_id'=>$version,
        'photo'=>$public['photo'],'media'=>$snap['attachments'][0]['file_unique_id']];
}

/** An old CID10 receipt may lack a journal timestamp; use only the exact
 * registered prior provider snapshot. For CID6 preserve the verified clock. */
function tg279ReadyPriorAt(array $spec,array $row,array $prior):?int
{
    try{
        $snap=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        $edit=$snap['raw_body']['edit_date']??null;
        if($spec['cid']===6){
            if(!is_int($prior['at']??null)||$prior['at']<=0)return null;
            return max(intdiv($prior['at'],1000),is_int($edit)&&$edit>0?$edit:0);
        }
        if($spec['cid']!==10||!is_int($edit)||$edit<=0)return null;
        if(isset($prior['verified_at'])&&!is_int($prior['verified_at']))return null;
        return max($edit,$prior['verified_at']??0);
    }catch(Throwable $e){return null;}
}
/** Check an internally admitted READY decision against the already validated
 * exact public/registry prior. This is not a provider permit; run() must check
 * the signed pass, pinned selection and latest revision again before intent. */
function tg279ReadyOrder(array $spec,array $row,array $price,array $prior,array $current):bool
{
    try{
        $proof=$row['ready_decision_order']??null;$receipt=$proof['receipt']??null;
        $sha=static fn($x)=>is_string($x)&&preg_match('/\A[a-f0-9]{64}\z/D',$x)===1;
        if(!is_array($proof)||!is_array($receipt)||($receipt['kind']??null)!=='ready-generation-v2'
            ||($receipt['schema']??null)!==1||!$sha($receipt['receipt_sha256']??null)
            ||!$sha($receipt['generation']??null)||!$sha($receipt['scope_sha256']??null)
            ||!$sha($receipt['record_marks_sha256']??null)||!$sha($proof['revision']??null))return false;
        $digest=$receipt['receipt_sha256'];unset($receipt['receipt_sha256']);
        if(!hash_equals($digest,hash('sha256',json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))))return false;
        $start=strtotime($receipt['started_at']??'');$now=$row['now'];
        if(!is_int($start)||gmdate('c',$start)!==$receipt['started_at']||!is_int($now)
            ||!is_int($receipt['source_epoch']??null)||!is_int($receipt['deadline']??null)||!is_int($receipt['admit_until']??null)
            ||$receipt['source_epoch']>$start||$receipt['source_epoch']<=$now-900||$start>$now
            ||$now>=$receipt['admit_until']||$receipt['admit_until']!==$receipt['deadline']-60
            ||$receipt['deadline']>$receipt['source_epoch']+900)return false;
        $cid=$spec['cid'];$pub=(int)$row['publication_id'];$version=(int)$row['version_id'];
        if(!in_array($cid,[6,10],true)||$pub<1||$version<1||($prior['state']??null)!==($cid===6?'verified':'confirmed')
            ||($prior['tv']??null)!==$spec['tv']||($prior['mid']??null)!==$spec['mid']||($prior['publication_id']??null)!==$pub
            ||($prior[$cid===6?'new_version':'version_id']??null)!==$version
            ||($cid===6&&(($prior['url']??null)!==$spec['url']||($prior['platform']??null)!=='telegram'))
            ||!$sha($prior['record_id']??null)||!$sha($prior['terms_sha256']??null)||!$sha($prior['source_hash']??null)
            ||($current['source_hash']??null)!==$prior['source_hash']||($current['version_id']??null)!==$version
            ||$prior['record_id']===$price['record_id']||($proof['prior']??null)!==tg279Hash($prior)
            ||($proof['record']??null)!==$price['record_id']||($proof['terms']??null)!==hash('sha256',$price['block'])
            ||($proof['url']??null)!==$spec['url']||($proof['publication']??null)!==$pub||($proof['version']??null)!==$version
            ||($proof['row']??null)!==tg279Hash([$row['snapshot_json'],$row['receipt_json']])
            ||($proof['date']??null)!==$price['observed_at']||($proof['expiry']??null)!==$price['expires_at'])return false;
        $before=tg279Epoch($prior['observed_at']);$after=tg279Epoch($price['observed_at']);$expiry=tg279Epoch($price['expires_at']);
        $priorAt=tg279ReadyPriorAt($spec,$row,$prior);
        // The individual offer expiry is relative to the exact export, not
        // the earlier generation start. The pass admission/deadline is still
        // capped by source_epoch+900 and is never renewed by this offer clock.
        $generated=is_int($row['generatedAt']??null)?$row['generatedAt']:tg279Epoch($row['generatedAt']??'');
        if($generated<$receipt['source_epoch']||$generated<$now-120||$generated>$now+60
            ||$priorAt===null||($proof['prior_verified_at']??null)!==$priorAt||$priorAt<$before||$start<=$priorAt||$after>$before||$after>$now||$after<=$now-129600
            ||$expiry<=$now+65||$expiry>min($after+129600,$generated+900))return false;
        // A visible change is required, not just another observation timestamp.
        $suffix=static fn(int $t):string=>"\nЦена найдена мониторингом ".(new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i')." МСК. Стоимость и наличие могут измениться.";
        $tail=$suffix($after);
        if(!str_ends_with($price['block'],$tail))return false;
        $normal=substr($price['block'],0,-strlen($tail)).$suffix($before);
        return hash('sha256',$normal)!==$prior['terms_sha256'];
    }catch(Throwable $e){return false;}
}

/** $row adds generatedAt (UTC ISO string or epoch), now (epoch), public_html (/s/ readback). */
function tg279Plan(array $spec, array $row, array $offer, ?array $prior=null): array
{
    $tv=$spec['tv']; $mid=$spec['mid'];
    $generated=$row['generatedAt'];
    if (is_int($generated)) $generated=gmdate('Y-m-d\TH:i:s\Z',$generated);
    $price=tg279Price($tv,$offer,$generated,$row['now']);
    tg279PlainRoom($offer['roomType']);
    $current=tg279Current($spec,$row,$prior);
    if ($prior!==null) {
        tg279Need($prior['record_id']!==$price['record_id'],'already_confirmed');
        tg279Need(tg279Epoch($prior['observed_at']) < tg279Epoch($price['observed_at'])
            || tg279ReadyOrder($spec,$row,$price,$prior,$current),'not_newer');
    }
    $head=$current['base']."\n\n";
    $caption=$head.$price['block'];
    tg279Need($caption!==$current['caption'],'unchanged');
    tg279Need(tg279Units($caption)<=1024 && substr_count($caption,'💰')===1 && substr_count($caption,'₽')===1,'length');
    $entities=$current['heading'];
    $entities[]=['type'=>'text_link','offset'=>tg279Units($head.'💰 '),'length'=>tg279Units($price['amount']),'url'=>$current['url']];
    $out=['caption'=>$caption,'caption_entities'=>$entities,
        'reply_markup'=>['inline_keyboard'=>[[['text'=>$row['button_text'],'url'=>$current['url']]]]],
        'tv'=>$tv,'mid'=>$mid,'publication_id'=>$spec['publication'],'version_id'=>$current['version_id'],
        'source_hash'=>$current['source_hash'],'media'=>$current['media'],'photo'=>$current['photo'],
        'record_id'=>$price['record_id'],'observed_at'=>$price['observed_at'],'expires_at'=>$price['expires_at'],
        'source_event_id'=>$prior===null ? tg279Event($tv,$price['record_id'],$mid)
            : tg279TransitionEvent($tv,$price['record_id'],$mid,$spec['publication'],$current['version_id'])];
    $out['hash']=tg279Hash($out);
    return $out;
}

/**
 * Return only a hash-bound journal entry. Call after durable provider recording,
 * registry confirmation and fresh public readback. Any failure means unresolved,
 * including a delayed CDN. Reconcile from evidence without a second edit.
 */
function tg279Confirm(array $spec, array $plan, array $response, array $row): array
{
    $hash=$plan['hash']??null;
    unset($plan['hash']);
    tg279Need(tg279Hash($plan)===$hash && $plan['tv']===$spec['tv'] && $plan['mid']===$spec['mid']
        && $plan['publication_id']===$spec['publication'] && (int)$row['version_id']>$plan['version_id']
        && ($response['http']??null)===200 && ($response['data']['ok']??null)===true,'not_confirmed');
    $message=$response['data']['result']??null;
    $s=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $media=$message['photo']??null;
    tg279Need(is_array($message) && ($message['chat']['id']??null)===-1002262666616
        && ($message['chat']['type']??null)==='channel' && ($message['chat']['username']??null)==='any_toour'
        && ($message['message_id']??null)===$plan['mid'] && ($message['caption']??null)===$plan['caption']
        && ($s['text']??null)===$plan['caption'] && !isset($message['media_group_id'])
        && is_array($media) && in_array($plan['media'],array_column($media,'file_unique_id'),true)
        && is_array($message['caption_entities']??null) && is_array($s['markup']??null)
        && tg279Canonical($message['caption_entities'])===tg279Canonical($plan['caption_entities'])
        && tg279Canonical($s['markup'])===tg279Canonical($plan['caption_entities'])
        && ($message['reply_markup']['inline_keyboard']??null)===($s['keyboard']??null),'provider');
    $receipt=['state'=>'confirmed','plan_hash'=>$hash,'source_hash'=>tg279Source($spec,$row,$plan['photo']),
        'tv'=>$spec['tv'],'mid'=>$spec['mid'],'publication_id'=>$spec['publication'],'version_id'=>(int)$row['version_id'],
        'record_id'=>$plan['record_id'],'observed_at'=>$plan['observed_at']];
    if($plan['source_event_id']!==tg279Event($spec['tv'],$plan['record_id'],$spec['mid'])){
        tg279Need($plan['source_event_id']===tg279TransitionEvent($spec['tv'],$plan['record_id'],$spec['mid'],
            $spec['publication'],$plan['version_id']),'transition_event');
        $receipt['event_from_version']=$plan['version_id'];
    }
    $after=tg279Current($spec,$row,$receipt);
    tg279Need($after['media']===$plan['media'] && $after['photo']===$plan['photo'],'media');
    return $receipt;
}
