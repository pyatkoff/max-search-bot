<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-roster.php';
require_once __DIR__.'/telegram-fastfill.php';
// Diagnostic only. Existing registry546 SQL pins the project, platform and physical channel.
// This does not grant edit rights. The public post, current offer, journal and channel must
// be checked independently by the original publisher before any edit.
const TG259_READ_STATES = ['ok','scope','channel','claimed','binding','version','identity',
    'snapshot','manual_hold','media','markup','caption','prior_price','button','receipt_only'];

function tg259Read(array $spec, array $row): string
{
    return tgAnyTourRead($spec,$row,false);
}

function tgAnyTourRead(array $spec, array $row, bool $copy): string
{
    $positive = static fn($v):bool => (is_int($v)||is_string($v)) && preg_match('~\A[1-9][0-9]{0,17}\z~D',(string)$v)===1;
    $matches = static fn($value,$pin):bool => $positive($value) && $positive($pin) && (string)$value===(string)$pin;
    $tv=$spec['tv']??null; $mid=$spec['mid']??null;
    if (($spec['cid']??null)!==6 || !in_array($spec['group']??null,$copy ? ['moved','legacy'] : ['step3_227','wave1_20','xml12'],true)
        || !$positive($tv) || !$positive($mid) || ($spec['url']??null)!=='https://t.me/anytour/'.$mid) return 'scope';
    if (!$matches($row['post_channel_id']??null,6) || !$positive($row['config_version']??null)
        || !$matches($row['source_id']??null,$row['channel_source']??null)
        || !$matches($row['channel_active']??null,1) || !$matches($row['source_active']??null,1)
        || ($row['platform']??null)!=='telegram' || !in_array($row['channel_id']??null,['-1001845835645',-1001845835645],true)
        || ($row['canonical_bot_username']??null)!=='anyru_bot'
        || !is_string($row['button_text']??null) || trim($row['button_text'])===''
        || ($row['source_key']??null)!=='tg_anytour_msk' || ($row['bot_key']??null)!=='anyru_bot'
        || ($row['bot_url']??null)!=='https://t.me/anyru_bot') return 'channel';
    if (($row['state']??null)!=='sent' || !in_array($row['busy']??null,[0,'0'],true)) return 'claimed';
    if (!$matches($row['external_message_id']??null,$mid) || !$positive($row['publication_id']??null)
        || !$positive($row['version_id']??null)) return 'binding';
    if ($spec['group']==='wave1_20' && (!isset($spec['publication'],$spec['version']))) return 'scope';
    if (isset($spec['publication']) && !$matches($row['publication_id'],$spec['publication'])) return 'binding';
    if (isset($spec['version']) && !$matches($row['version_id'],$spec['version'])) return 'version';
    if (!is_string($row['snapshot_json']??null)) return 'snapshot';
    $s=json_decode($row['snapshot_json'],true,64);
    if (!is_array($s) || ($s['post_url']??null)!==$spec['url'] || !is_array($s['metadata']??null)) return 'snapshot';
    $m=$s['metadata']; $identity=false;
    foreach (['hotel_catalog_id','tourvisor_hotel_id','tourvisor_id'] as $key) {
        if (!isset($m[$key])) continue;
        if (!$matches($m[$key],$tv)) return 'identity';
        $identity=true;
    }
    if (!$identity || (isset($m['actual_message_id']) && !$matches($m['actual_message_id'],$mid))) return 'identity';
    if (isset($m['logical_id']) && (!is_string($m['logical_id']) ||
        (preg_match('~^commercial-(?:main-)?hotel-([1-9][0-9]*)-v[1-9][0-9]*$~D',$m['logical_id'],$a) && $a[1] !== (string)$tv))) return 'identity';
    if ((string)$mid==='1047' || ((int)$mid>=1820 && (int)$mid<=1834)
        || ($m['observation_kind']??null)==='public_read' || ($m['capability']??'supported')!=='supported') return 'manual_hold';
    $media=$s['attachments']??null;
    if (!is_array($media)||count($media)!==1 || ($media[0]['provider']??null)!=='telegram'
        || ($media[0]['type']??null)!=='image' || !is_string($media[0]['file_unique_id']??null)
        || trim($media[0]['file_unique_id'])==='' || !empty($s['media_group_id']) || !empty($m['media_group_id'])) return 'media';
    $text=$s['text']??null;
    if (!is_string($text) || trim($text)==='' || !mb_check_encoding($text,'UTF-8')) return 'caption';
    if (preg_match('~Цена найдена мониторингом|^\s*💰|[0-9][0-9 \x{00a0}\x{202f}]*₽~mu',$text)
        || isset($m['monitor_price_record_id']) || isset($m['promoted_price_observed_at'])) return 'prior_price';
    $old=mb_convert_encoding($text,'UTF-16LE','UTF-8');
    if (strlen($old)>2048) return 'caption';
    $markup=$s['markup']??null;
    if (!is_array($markup)||!array_is_list($markup)||count($markup)>100) return 'markup';
    foreach ($markup as $e) {
        $at=$e['offset']??null; $len=$e['length']??null;
        if (!is_string($e['type']??null) || $e['type']==='' || !is_int($at) || $at<0 || !is_int($len) || $len<=0
            || $at+$len>strlen($old)/2 || !mb_check_encoding(substr($old,2*$at,2*$len),'UTF-16LE')) return 'markup';
    }
    $token=$row['start_payload']??null;
    if (!is_string($token)||!preg_match('~\Ap_[A-Za-z0-9_-]{24}\z~D',$token)) return 'button';
    $keyboard=$s['keyboard']??null;
    if ($keyboard===[]||$keyboard===null) {
        $proof=is_string($row['receipt_json']??null)?json_decode($row['receipt_json'],true,64):null;
        return (($proof['button_verified']??false)===true || ($proof['public_readback_verified']??false)===true)
            ? 'receipt_only' : 'button';
    }
    if (!is_array($keyboard) || count($keyboard)!==1 || !is_array($keyboard[0]??null)
        || count($keyboard[0])!==1 || !is_array($keyboard[0][0]??null)) return 'button';
    $button=$keyboard[0][0];
    if (count($button)!==2 || ($button['url']??null)!=='https://t.me/anyru_bot?start='.$token
        || ($button['text']??null)!==$row['button_text']) return 'button';
    return 'ok';
}
// No I/O. Parent checks active release, source/XML revision, policy, channel rights,
// exclusive writer, outstanding claims and complete scoped registry before considering a plan.
function tg259Need(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException('tg259_'.$reason);
}

// Read-only catalogue identities cross-checked against step 3 and both continuation receipts.
// Public route material cannot authorize an edit. Null publication IDs require the registry pin.
function tg259Spec(array $spec): array
{
    $routes=TelegramPriceRoster::all();
    $tv=$spec['tv']??null;
    tg259Need(is_int($tv) && isset($routes[$tv]), 'hotel');
    $row=$routes[$tv];
    tg259Need($row['cid']===6,'physical_channel');
    [$mid,$group,$pub,$ver]=[$row['mid'],$row['group'],$row['publication'],$row['version']];
    tg259Need(($spec['cid']??null)===6 && ($spec['mid']??null)===$mid
        && ($spec['group']??null)===$group && ($spec['url']??null)==='https://t.me/anytour/'.$mid, 'route');
    foreach (['publication'=>$pub,'version'=>$ver] as $key=>$v) {
        tg259Need(!isset($spec[$key]) || $spec[$key]===$v, 'historical');
        $spec[$key]=$v;
    }
    return $spec;
}

// Reject any new markup. All 259 checked captions are plain text. Telegram wraps emoji in <i><b>.
function tg259Public(string $html, array $spec): array
{
    return tgAnyTourPublic($html,$spec,false);
}

function tgAnyTourPublic(string $html, array $spec, bool $copy): array
{
    $s=$copy ? tg218Spec($spec) : tg259Spec($spec);
    tg259Need($html!=='' && strlen($html)<=4000000 && mb_check_encoding($html,'UTF-8'), 'page');
    $doc=new DOMDocument();
    tg259Need(@$doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING), 'html');
    $xp=new DOMXPath($doc);
    $roots=$xp->query('//*[@data-post="anytour/'.$s['mid'].'"]');
    tg259Need($roots->length===1, 'identity');
    $root=$roots[0];
    $find=static fn(string $name)=>$xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " tgme_widget_message_'.$name.' ")]',$root);
    $one=static function(string $name)use($find): DOMElement {
        $nodes=$find($name);
        tg259Need($nodes->length===1, 'structure');
        return $nodes[0];
    };
    foreach (['grouped','grouped_wrap','video_wrap','audio','voice','document_wrap'] as $name)
        tg259Need($find($name)->length===0,'media');
    tg259Need(!$root->hasAttribute('data-group') && !$root->hasAttribute('data-media-group-id')
        && $one('photo_wrap')->getAttribute('href')===$s['url'] && $one('date')->getAttribute('href')===$s['url']
        && $one('owner_name')->getAttribute('href')==='https://t.me/anytour','page_identity');
    $keyboard=$one('inline_keyboard'); $row=$one('inline_row'); $button=$one('inline_button');
    tg259Need($button->tagName==='a' && $button->parentNode===$row && $row->parentNode===$keyboard
        && $xp->query('.//a',$keyboard)->length===1
        && in_array('url_button',explode(' ',$button->getAttribute('class')),true),'public_button');
    $label=$one('inline_button_text');
    tg259Need($label->parentNode===$button && $label->textContent===$button->textContent,'button_text');
    $url=$button->getAttribute('href');
    tg259Need(preg_match('~\Ahttps://t\.me/anyru_bot\?start=p_[A-Za-z0-9_-]{24}\z~D',$url)===1,'button_url');
    tg259Need(preg_match('~(?:^|\s)([0-9]{5,22}) [0-9]+_[0-9]+(?:$|\s)~D',$one('photo_wrap')->getAttribute('class'),$photo)===1,'public_photo');
    $body=TelegramFastfillPublic::caption($one('text'));
    $buttonText=TelegramFastfillPublic::caption($label);
    tg259Need($buttonText['caption_entities']===[] && ($copy || $body['caption_entities']===[]),'new_markup');
    $seen=['caption'=>$body['caption'],'photo'=>$photo[1],'buttons'=>[['text'=>$buttonText['caption'],'url'=>$url]]];
    if ($copy) $seen['caption_entities']=$body['caption_entities'];
    return $seen;
}

function tg259Hash(array $value): string
{
    return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));
}

// Validate the real row and public page before deriving any plan. A previous edit is
// accepted only on an exact, confirmed journal match for its latest publication version.
/** The bot handling inbound updates may have already persisted the exact edit. */
function tg259NativeEvent(array $row,array $meta):bool
{
    $receipt=json_decode($row['receipt_json']??'{}',true,32,JSON_THROW_ON_ERROR);
    $v=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $edit=$v['raw_body']['edit_date']??null;
    // The native update of @anytour/1746 won registration, then the
    // observed-button confirmation replaced its receipt (not its snapshot).
    // Only the exact immutable version/receipt from that known race is
    // equivalent to the original event receipt. All other event and
    // observedVersion checks still apply; this never admits an edit.
    $registered2932=(int)($row['publication_id']??0)===4395
        && (int)($row['version_id']??0)===46104
        && (int)($row['post_channel_id']??0)===6
        && (string)($row['external_message_id']??'')==='1746'
        && (string)($row['channel_id']??'')==='-1001845835645'
        && hash('sha256',$row['snapshot_json'])==='94094b95667424d7a6ff2d02e7e270cba83d47a2d2c87671513e60eba3af6adf'
        && hash('sha256',$row['receipt_json']??'')==='dcf4c3c8adad448cedcdedd1f0c5605d4e8cb0efcf287018089d2fb61fc7ecce'
        && ($v['metadata']??null)===$meta
        && !array_key_exists('event_id',$receipt)
        && ($receipt['verified']??false)===true && ($receipt['write_attempts']??null)===0
        && ($receipt['content_preserved']??false)===true && ($receipt['button_verified']??false)===true;
    return ($meta['source_sequence_scope']??null)==='telegram_update_id'
        && preg_match('/\A[0-9]{1,20}\z/D',(string)($meta['source_sequence']??''))===1
        && preg_match('/\A[a-f0-9]{64}\z/D',$meta['source_event_id']??'')===1
        && (($receipt['event_id']??null)===$meta['source_event_id'] || $registered2932)
        && ($receipt['verified']??false)===true && empty($receipt['reconciled'])
        && ($meta['capability']??null)==='supported' && !isset($meta['observation_kind'])
        && is_int($edit) && $edit>0 && ($meta['source_revision_ms']??null)===(string)($edit*1000);
}
function tg259ObservedPrior(array $row,array $meta,array $r):bool
{
    return isset($r['observed_event']) && tg259NativeEvent($row,$meta)
        && $r['observed_event']===$meta['source_event_id']
        && ($r['observed_snapshot']??null)===tg259Hash([$row['snapshot_json'],$row['receipt_json']]);
}

/** A confirmed public price can be newer than the last native registry row.
 * Keep that row's complete receipt as the only authority for registry fields. */
function tg259RegistryPrior(array $s,array $row,array $mark):array
{
    $proof=$mark['public_readback'];$prior=$proof['registry'];
    tg259Need(!isset($prior['public_readback']) && $s['cid']===6
        && ($proof['kind']??null)==='transport-public-v1'
        && ($prior['state']??null)==='verified' && ($mark['state']??null)==='verified'
        && (int)$row['version_id']===$mark['new_version'] && (int)$row['publication_id']===$mark['publication_id']
        && $mark['tv']===$s['tv'] && $mark['mid']===$s['mid'] && $mark['url']===$s['url']
        && $mark['at']>$prior['at'] && $proof['checked']>=intdiv($mark['at'],1000)+300
        && $proof['row']===tg259Hash([$row['snapshot_json'],$row['receipt_json']])
        && $proof['seal']===tg259Hash([$proof['evidence'],$proof['row'],$proof['checked'],$prior,
            $mark['plan_hash'],$mark['record_id'],$mark['observed_at'],$mark['next_hash'],$mark['terms_sha256'],$mark['amount'],$mark['at']]),'public_transport');
    foreach(['tv','mid','url','platform','publication_id','new_version','binding_sha256','source_hash']as $key)
        tg259Need($mark[$key]===$prior[$key],'public_transport_pin');
    return $prior;
}

function tg259Current(array $spec, array $row, ?array $prior=null): array
{
    return tgAnyTourCurrent($spec,$row,$prior,false);
}

function tgAnyTourCurrent(array $spec, array $row, ?array $prior, bool $copy): array
{
    $s=$copy ? tg218Spec($spec) : tg259Spec($spec);
    $tv=$s['tv']; $mid=$s['mid']; $url=$s['url'];
    $pub=(int)($row['publication_id']??0); $ver=(int)($row['version_id']??0);
    tg259Need(is_string($row['snapshot_json']??null) && is_string($row['public_html']??null),'row');
    $v=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $meta=$v['metadata']??null; $raw=$v['raw_body']??null; $text=$v['text']??null;
    $markup=$v['markup']??null;
    tg259Need(is_array($markup) && ($copy || $markup===[]) && is_array($raw['caption_entities']??[])
        && tg279Canonical($markup)===tg279Canonical($raw['caption_entities']??[]),'markup');
    tg259Need(is_array($meta) && is_array($raw) && is_string($text) && ($v['format']??null)==='native'
        && ($raw['caption']??null)===$text
        && ($raw['entities']??[])===[] && !isset($raw['text']) && empty($raw['media_group_id'])
        && empty($raw['show_caption_above_media']) && empty($raw['has_media_spoiler'])
        && empty($row['claim_token']) && empty($row['claimed_at'])
        && in_array($row['config_version']??null,[2,'2'],true),'snapshot');
    tg259Need(($raw['chat']['type']??null)==='channel' && ($raw['chat']['username']??null)==='anytour'
        && in_array($raw['chat']['id']??null,[-1001845835645,'-1001845835645'],true)
        && in_array($raw['message_id']??null,[$mid,(string)$mid],true),'raw_identity');
    $seen=tgAnyTourPublic($row['public_html'],$s,$copy);
    $button=['text'=>$row['button_text'],'url'=>'https://t.me/anyru_bot?start='.$row['start_payload']];
    $public=$prior['public_readback']??null;
    if($public!==null){
        tg259Need(hash('sha256',$seen['caption'])===$prior['next_hash'],'public_transport_caption');
        $prior=tg259RegistryPrior($s,$row,$prior);
    }
    tg259Need(($public!==null || $seen['caption']===$text) && $seen['buttons']===[$button]
        && ($raw['reply_markup']['inline_keyboard']??null)===($v['keyboard']??null),'public_mismatch');
    $media=$v['attachments'][0]['file_unique_id']??null;
    tg259Need(is_string($media) && $media!=='' && is_array($raw['photo']??null)
        && in_array($media,array_column($raw['photo'],'file_unique_id'),true),'raw_photo');
    if ($copy) tg218NativePhoto($raw,$media);
    $sourceHash=tg279Source($s,$row,$seen['photo']);
    $base=$text;
    $legacy=$copy && $prior!==null && !array_key_exists('record_id',$prior);
    if ($copy) tg218Baseline($s,$seen,$markup,$prior===null || $legacy);
    if (($prior['state']??null)==='withdrawn') {
        tg259Need(tgAdBlank($s,$row,$prior) && $prior['source_hash']===$sourceHash && !$legacy,'withdrawn_version');
        if(isset($prior['observed_event'])){
            $v['metadata']['hotel_catalog_id']??=$tv;
            $row['snapshot_json']=json_encode($v,JSON_THROW_ON_ERROR);
        }
        $s['version']=$ver;
    } elseif ($prior!==null) {
        $observed=tg259ObservedPrior($row,$meta,$prior);
        tg259Need(($prior['state']??null)==='verified' && ($prior['new_version']??null)===$ver
            && is_int($prior['at']??null) && $prior['at']>0 && $ver>($s['version']??0)
            && ($prior['next_hash']??null)===hash('sha256',$text)
            && ($prior['platform']??null)==='telegram' && ($prior['url']??null)===$url
            && ($observed || (($meta['observation_kind']??null)==='authorized_admin_content_edit'
            && ($meta['source_event_id']??null)==='promoted-price:'.$pub.':'.$prior['at'])),'prior');
        if ($legacy) tg218Promoted($s,$prior,$ver);
        else tg259Need(($prior['source_hash']??null)===$sourceHash
            && ($prior['publication_id']??null)===$pub && ($prior['tv']??null)===$tv && ($prior['mid']??null)===$mid
            && preg_match('~\A[a-f0-9]{64}\z~D',$prior['record_id']??'')===1,'prior');
        $parts=explode("\n\n💰 ",$text);
        tg259Need(count($parts)===2 && count(explode("\n",$parts[1]))===6
            && preg_match('/^Цена найдена мониторингом ([0-9.]{10}, [0-9:]{5}) МСК\./mu',$parts[1],$m)===1,'old_price');
        $stamp=DateTimeImmutable::createFromFormat('!d.m.Y, H:i',$m[1],new DateTimeZone('Europe/Moscow'));
        tg259Need($stamp && $stamp->format('d.m.Y, H:i')===$m[1]
            && ($legacy ? $stamp->getTimestamp()<=intdiv($prior['at'],1000)
                : $stamp->getTimestamp()===intdiv(tg279Epoch($prior['observed_at']),60)*60)
            && (($observed && !isset($meta['promoted_price_observed_at']))
                || ($meta['promoted_price_observed_at']??null)===gmdate(DATE_ATOM,$stamp->getTimestamp())),'old_observation');
        // Only this in-memory editorial view inherits the authenticated hotel binding.
        if($observed)$v['metadata']['hotel_catalog_id']??=$tv;
        $base=$parts[0];
        $s['version']=$ver;
        $v['text']=$v['raw_body']['caption']=$base;
        unset($v['metadata']['promoted_price_observed_at']);
        $row['snapshot_json']=json_encode($v,JSON_THROW_ON_ERROR);
    }
    $status=tgAnyTourRead($s,$row,$copy);
    tg259Need($status==='ok',$status);
    tg259Need(preg_match('/💰|₽|Цена найдена мониторингом/u',$base)===0,'editorial');
    $binding=tg259Hash([$tv,$url,$pub,$mid,$s['group'],(int)$row['source_id'],$row['source_key'],
        (int)$row['config_version'],$base,$button,$media,$seen['photo']]);
    if ($copy) {
        tg259Need(hash('sha256',$base)===$s['base'],'copy_editorial');
        $binding=tg259Hash([$binding,tg279Canonical($markup)]);
    }
    if ($prior!==null && !$legacy) tg259Need(($prior['binding_sha256']??null)===$binding,'changed');
    $extra=$copy ? ['caption_entities'=>$markup,'legacy_observed'=>$legacy ? $stamp->getTimestamp() : null] : [];
    return $extra+['base'=>$base,'caption'=>$seen['caption'],'version_id'=>$ver,'publication_id'=>$pub,'source_hash'=>$sourceHash,
        'binding_sha256'=>$binding,'button'=>$button,'photo'=>$seen['photo'],'media'=>$media];
}

// Use only the first offer of a verified hotel-1589-v1 export.
// $row adds generatedAt (UTC ISO string or epoch), now (epoch), public_html (/s/ readback).
function tg259Plan(array $spec, array $row, array $offer, ?array $prior=null): array
{
    return tgAnyTourPlan($spec,$row,$offer,$prior,false);
}

function tgAnyTourPlan(array $spec, array $row, array $offer, ?array $prior, bool $copy): array
{
    $s=$copy ? tg218Spec($spec) : tg259Spec($spec); $tv=$s['tv'];
    $generated=$row['generatedAt'];
    if (is_int($generated)) $generated=gmdate('Y-m-d\TH:i:s\Z',$generated);
    $price=tg279Price($tv,$offer,$generated,$row['now']);
    tg279PlainRoom($offer['roomType']);
    $current=tgAnyTourCurrent($s,$row,$prior,$copy);
    if (isset($current['legacy_observed'])) {
        tg259Need($current['legacy_observed'] < intdiv(tg279Epoch($price['observed_at']),60)*60,'not_newer');
    } elseif ($prior!==null) {
        tg259Need($prior['record_id']!==$price['record_id'],'already_confirmed');
        $before=tg279Epoch($prior['observed_at']);$after=tg279Epoch($price['observed_at']);
        // Only the two reviewed copy routes can replace a different minimum from
        // the same second. The writer rechecks this READY selection before intent.
        $tie=$row['ready_same_second']??null;
        tg259Need($before<$after || tg279ReadyOrder($s,$row,$price,$prior,$current) || ($before===$after && $copy && in_array($tv,[1429,28581],true)
            && $prior['state']==='verified' && is_array($tie)
            && ($tie['prior']??null)===tg279Hash($prior) && ($tie['record']??null)===$price['record_id']
            && is_int($tie['epoch']??null) && $tie['epoch']>intdiv($prior['at'],1000)
            && $tie['epoch']<=$row['now'] && $before<=intdiv($prior['at'],1000)
            && hash('sha256',$price['block'])!==($prior['terms_sha256']??null)),'not_newer');
    }
    // The checked prior must be the exact terminal suffix. No generic search or replacement.
    $caption=$current['base']."\n\n".$price['block'];
    tg259Need(tg279Units($caption)<=1024,'caption_too_long');
    tg259Need($caption!==$current['caption']
        && substr_count($caption,'💰')===1 && substr_count($caption,'₽')===1,'not_newer');
    $out=['caption'=>$caption,'caption_entities'=>$current['caption_entities']??[],'reply_markup'=>['inline_keyboard'=>[[$current['button']]]],
        'tv'=>$tv,'mid'=>$s['mid'],'publication_id'=>$current['publication_id'],'version_id'=>$current['version_id'],
        'source_hash'=>$current['source_hash'],'media'=>$current['media'],'photo'=>$current['photo'],
        'record_id'=>$price['record_id'],'observed_at'=>$price['observed_at'],'expires_at'=>$price['expires_at'],
        'binding_sha256'=>$current['binding_sha256']];
    $out['hash']=tg259Hash($out);
    return $out;
}

// Only after the canonical provider response, registration and a fresh public read.
// No journal writes here. On mismatch keep the outstanding edit fenced for reconciliation.
function tg259Confirm(array $spec, array $plan, array $response, array $row): array
{
    return tgAnyTourConfirm($spec,$plan,$response,$row,false);
}

function tgAnyTourConfirm(array $spec, array $plan, array $response, array $row, bool $copy): array
{
    $s=$copy ? tg218Spec($spec) : tg259Spec($spec);
    $hash=$plan['hash']??null; unset($plan['hash']);
    $pub=(int)$row['publication_id']; $ver=(int)$row['version_id']; $at=$row['request_at']??null;
    tg259Need(tg259Hash($plan)===$hash && $plan['tv']===$s['tv'] && $plan['mid']===$s['mid']
        && $plan['publication_id']===$pub && $plan['version_id']<$ver && is_int($at) && $at>0
        && intdiv($at,1000)<tg279Epoch($plan['expires_at']) && intdiv($at,1000)>=tg279Epoch($plan['observed_at'])
        && ($response['transport_error']??null)===false && ($response['http']??null)===200
        && ($response['data']['ok']??null)===true,'unconfirmed');
    $msg=$response['data']['result']??null;
    tg259Need(is_array($msg) && ($msg['chat']['id']??null)===-1001845835645 && ($msg['chat']['username']??null)==='anytour'
        && ($msg['chat']['type']??null)==='channel' && ($msg['message_id']??null)===$s['mid']
        && is_int($msg['edit_date']??null) && $msg['edit_date']>0 && !isset($msg['media_group_id'])
        && ($msg['caption']??null)===$plan['caption'] && is_array($msg['caption_entities']??[])
        && tg279Canonical($msg['caption_entities']??[])===tg279Canonical($plan['caption_entities'])
        && is_array($msg['photo']??null) && in_array($plan['media'],array_column($msg['photo'],'file_unique_id'),true)
        && is_array($msg['reply_markup']['inline_keyboard'][0]??null)
        && array_keys($msg['reply_markup'])===['inline_keyboard'] && array_keys($msg['reply_markup']['inline_keyboard'])===[0]
        && tg279Canonical($msg['reply_markup']['inline_keyboard'][0])===tg279Canonical($plan['reply_markup']['inline_keyboard'][0]),'provider');
    if ($copy) tg218Provider($msg,$row,$plan['media']);
    $receipt=['state'=>'verified','platform'=>'telegram','url'=>$s['url'],'tv'=>$s['tv'],'mid'=>$s['mid'],
        'publication_id'=>$pub,'version'=>$plan['version_id'],'new_version'=>$ver,'at'=>$at,
        'plan_hash'=>$hash,'source_hash'=>tg279Source($s,$row,$plan['photo']),'binding_sha256'=>$plan['binding_sha256'],
        'record_id'=>$plan['record_id'],'observed_at'=>$plan['observed_at'],'next_hash'=>hash('sha256',$plan['caption'])];
    if(isset($row['observed_event'])){
        $receipt['observed_event']=$row['observed_event'];
        $receipt['observed_snapshot']=tg259Hash([$row['snapshot_json'],$row['receipt_json']]);
    }
    $after=tgAnyTourCurrent($s,$row,$receipt,$copy);
    tg259Need(tg279Canonical($after['caption_entities']??[])===tg279Canonical($plan['caption_entities']),'changed_markup');
    tg259Need($after['caption']===$plan['caption'] && $after['media']===$plan['media'] && $after['photo']===$plan['photo'],'changed');
    return $receipt;
}
