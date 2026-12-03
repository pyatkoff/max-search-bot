<?php
declare(strict_types=1);

function monitor_tv1582_saved_snapshot(): array {
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Moscow'));
    return hook_snapshots([['tourvisor_hotel_id'=>1582]], $today)[1582];
}

function monitor_tv1582_require_original_minimum(array $snapshot): array {
    $price = monitor_price_observation($snapshot, 1582, time());
    hook_need($price['record_id'] === '090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943'
        && (float)$price['price'] === 132270.0 && $price['offer']['departureDate'] === '2026-12-06'
        && (string)$price['offer']['searchId'] === '14304471041', 'tv1582_latest_minimum_changed_stop');
    return $snapshot;
}

function monitor_tv1582_saved_minimum(): array {
    return monitor_tv1582_require_original_minimum(monitor_tv1582_saved_snapshot());
}

function monitor_tv1582_feed_before(string $name, string $xml): void {
    $pins = ['max_1582'=>'36a11f644a4acf47806f00bd21cefd8959c97cd9b0dc5140c16113c912b703e6',
        'tg_1582'=>'a4af7131f40dc6ce363ee4f6a261848c37fbec50e2aaa227513372ae5deb239c'];
    if ($name === 'hotel-posts-max.xml') unset($pins['tg_1582']);
    elseif ($name === 'hotel-posts-telegram.xml') unset($pins['max_1582']);
    else hook_need($name === 'hotel-posts-all.xml', 'tv1582_feed_name_stop');
    hook_need(stripos($xml, '<!DOCTYPE') === false && stripos($xml, '<!ENTITY') === false, 'tv1582_original_offer_changed_stop');
    $doc = new DOMDocument();
    $prior = libxml_use_internal_errors(true);
    try { $loaded = $doc->loadXML($xml, LIBXML_NONET); }
    finally { libxml_clear_errors(); libxml_use_internal_errors($prior); }
    hook_need($loaded, 'tv1582_original_offer_changed_stop');
    $xpath = new DOMXPath($doc);
    foreach ($pins as $id=>$digest) {
        $nodes = $xpath->query('/yml_catalog/shop/offers/offer[@id="'.$id.'"]');
        hook_need($nodes && $nodes->length === 1 && hash('sha256', $doc->saveXML($nodes[0])) === $digest
            && preg_match_all('~<offer id="'.$id.'">.*?</offer>~s', $xml, $matches) === 1
            && $matches[0][0] === $doc->saveXML($nodes[0]), 'tv1582_original_offer_changed_stop');
    }
}

function monitor_tv1582_public_caption(string $html): string {
    $doc = new DOMDocument();
    hook_need($doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 'tv1582_tg_page_invalid_stop');
    $xpath = new DOMXPath($doc);
    $posts = $xpath->query('//*[@data-post]');
    hook_need($posts && $posts->length === 1 && $posts[0]->getAttribute('data-post') === 'any_toour/147', 'tv1582_tg_message_changed_stop');
    $class = static fn(string $c): string => ".//*[contains(concat(' ',normalize-space(@class),' '),' $c ')]";
    $captions = $xpath->query($class('tgme_widget_message_text'), $posts[0]);
    $photos = $xpath->query($class('tgme_widget_message_photo_wrap'), $posts[0]);
    hook_need($captions && $captions->length === 1 && $photos && $photos->length === 1, 'tv1582_tg_media_changed_stop');
    $caption = html_entity_decode((string)preg_replace('/<[^>]+>/u', ' ', $doc->saveHTML($captions[0])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return hash('sha256', trim((string)preg_replace('/\s+/u', ' ', $caption)));
}

function monitor_tv1582_telegram_before(): void {
    $body = '';
    $request = curl_init('https://telegram.me/any_toour/147?embed=1&mode=tme');
    curl_setopt_array($request, [CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>20, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_USERAGENT=>'Mozilla/5.0', CURLOPT_HTTPHEADER=>['Cache-Control: no-cache'],
        CURLOPT_WRITEFUNCTION=>static function ($unused, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 1000000) return 0;
            $body .= $chunk;
            return strlen($chunk);
        }]);
    try {
        hook_need(curl_exec($request) === true && curl_getinfo($request, CURLINFO_RESPONSE_CODE) === 200, 'tv1582_tg_read_failed_stop');
    } finally { curl_close($request); }
    hook_need(monitor_tv1582_public_caption($body) === 'cfa4a2c96c779da0077a775e79a0b94d2fe34a2febc439399d785f4580438b2e',
        'tv1582_tg_caption_changed_stop');
}

/** Check the ordinary editor's recorded result against the retained plan. */
function monitor_tv1582_post_receipt(array $plan, array $receipt, int $version): void {
    $max = $plan['platform'] === 'max';
    $url = ($max ? 'https://max.ru/id9704048781_1_bot' : 'https://t.me/anyru_bot').'?start='.$plan['token'];
    $fields = ['logical_id'=>$plan['logical_id'], 'platform'=>$plan['platform'], 'channel_id'=>$max ? '-80492244209683' : '-1002262666616',
        'post_url'=>$plan['post_url'], 'message_id'=>$plan['message_id'], 'publication_id'=>$plan['publication_id'], 'version_id'=>$version,
        'previous_version_id'=>$plan['old_version_id'], 'button_url'=>$url, 'button_text'=>'✈️ Узнать стоимость тура',
        'text_sha256'=>hash('sha256',$plan['text']), 'photo_signature'=>$plan['photo_signature'], 'source_key'=>$max ? 'max_anytour_msk1' : 'tg_anytour_msk',
        'content_updated'=>true, 'state'=>'sent', 'body_photo_button_verified'=>true, 'existing_message_reused'=>true,
        'monitor_price'=>$plan['monitor_price'], 'text'=>$plan['text'], 'price_link_verified'=>true, 'price_link_url'=>$url];
    hook_need($receipt === $fields, 'tv1582_stock_receipt_changed_stop');
}

/** Read only the fixed Telegram publication and its old version for a completed child. */
function monitor_tv1582_telegram_context(array $base, int $version): array {
    hook_need($version>18662,'tv1582_tg_registry_changed_stop');
    ob_start();
    try { require_once getcwd().'/config.php'; require_once getcwd().'/services/ChannelPostRuntime.php'; }
    finally { ob_end_clean(); }
    $registry = new ChannelPostRegistryService(ConversationDb::connection());
    $old = $registry->versionForPublication(378,18662);
    $current = $registry->publication(378);
    $edited = $registry->versionForPublication(378,$version);
    foreach ([$old,$current,$edited] as $p) {
        hook_need(is_array($p) && $p['project_key']==='anytour' && $p['platform']==='telegram' && $p['bot_key']==='anyru_bot'
            && $p['channel_id']==='-1002262666616' && $p['external_message_id']==='147' && (int)$p['publication_id']===378
            && $p['snapshot']['post_url']==='https://t.me/any_toour/147', 'tv1582_tg_registry_changed_stop');
    }
    $photos = $old['snapshot']['attachments'] ?? [];
    hook_need(is_array($photos) && count($photos)===1 && ($photos[0]['type']??null)==='image'
        && ($photos[0]['provider']??null)==='telegram' && !empty($photos[0]['file_unique_id']), 'tv1582_tg_registry_changed_stop');
    $rows = json_decode(gzdecode(base64_decode(HOOK_ROSTER_GZIP_B64,true)),true,64,JSON_THROW_ON_ERROR)['rows'];
    $matches = array_values(array_filter($rows, static fn(array $r):bool=>$r['tourvisor_hotel_id']===1582));
    hook_need(count($matches)===1 && $matches[0]['feed_binding']===$base['feed_binding'], 'tv1582_tg_registry_changed_stop');
    $price=$base['posts']['max:voyage-belek']['plan']['monitor_price'];
    $text=monitor_hook_draft($matches[0]['templates']['telegram'],$price);
    $image=$edited['snapshot']['attachments']??[];
    hook_need((int)$edited['version_id']===$version && ($edited['snapshot']['text']??null)===$text
        && ($edited['snapshot']['metadata']['monitor_price_record_id']??null)===$price['record_id'] && count($image)===1
        && ($image[0]['type']??null)==='image' && ($image[0]['provider']??null)==='telegram'
        && ($image[0]['file_unique_id']??null)===$photos[0]['file_unique_id'], 'tv1582_tg_registry_changed_stop');
    return ['text'=>$text, 'photo_signature'=>'telegram:'.$photos[0]['file_unique_id'], 'token'=>$current['start_payload']];
}

/** Verify the editable caption, retained image, CTA and exact hyperlink in the actual Telegram response. */
function monitor_tv1582_telegram_response(array $response, array $plan): void {
    $error='tv1582_tg_response_changed_stop';
    $message=$response['data']['result']??null;
    hook_need(($response['http']??null)===200 && ($response['data']['ok']??null)===true && is_array($message)
        && (string)($message['message_id']??'')==='147' && (string)($message['chat']['id']??'')==='-1002262666616'
        && ($message['chat']['username']??null)==='any_toour' && ($message['caption']??null)===$plan['text'], $error);
    $snap=ChannelPostIncomingAdapter::telegramSnapshot($message);
    $photo=$snap['attachments'][0]??[];
    $url='https://t.me/anyru_bot?start='.$plan['token'];
    hook_need(is_array($snap) && ($snap['text']??null)===$plan['text'] && ($snap['post_url']??null)===$plan['post_url']
        && count($snap['attachments'])===1 && ($photo['type']??null)==='image' && ($photo['provider']??null)==='telegram'
        && 'telegram:'.($photo['file_unique_id']??'')===$plan['photo_signature']
        && ChannelPostIncomingAdapter::containsOnlyButton($snap,$url,'✈️ Узнать стоимость тура'), $error);
    $label='От 132 270 ₽';
    $parts=explode($label,$plan['text']);
    hook_need(count($parts)===2 && str_ends_with($parts[0],'💰 ') && str_starts_with($parts[1],' за двоих'), $error);
    $units=static fn(string $s):int=>preg_match_all('/./us',$s)+preg_match_all('/[\x{10000}-\x{10FFFF}]/u',$s);
    $offset=$units($parts[0]);$length=$units($label);$link=$plan['price_link']??[];
    $entity=['type'=>'text_link','offset'=>$offset,'length'=>$length,'url'=>$url];
    $titleEnd=strpos($parts[0],"\n");hook_need($titleEnd!==false && $titleEnd>0,$error);
    $escape=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $html='<b>'.$escape(substr($parts[0],0,$titleEnd)).'</b>'.$escape(substr($parts[0],$titleEnd))
        .'<a href="'.$escape($url).'">'.$escape($label).'</a>'.$escape($parts[1]);
    hook_need($link===['url'=>$url,'label'=>$label,'offset'=>$offset,'length'=>$length,'telegram_entities'=>[$entity],'max_html'=>$html]
        && is_array($message['caption_entities']??null) && array_is_list($message['caption_entities']), $error);
    $seen=0;
    foreach ($message['caption_entities'] as $item) {
        hook_need(is_array($item),$error);
        if (($item['type']??null)!=='text_link') continue;
        $from=$item['offset']??null;$size=$item['length']??null;
        hook_need(is_int($from) && $from>=0 && is_int($size) && $size>0,$error);
        if ($from < $offset+$length && $from+$size > $offset) {
            hook_need($from===$offset && $size===$length && ($item['url']??null)===$url,$error);
            $seen++;
        }
    }
    hook_need($seen===1,$error);
}

/** Admit exactly the original prefix, the adopted MAX, or a complete ordinary Telegram edit. */
function monitor_tv1582_child_transitions(array $base, array $tail, string $pin, ?array $telegram): array {
    if (!$tail) return $base;
    $maxKey='max:voyage-belek';$tgKey='telegram:voyage-belek';
    $state=$base;$max=&$state['posts'][$maxKey];
    $receipt=$tail[0]['posts'][$maxKey]['receipt']??[];
    monitor_tv1582_post_receipt($max['plan'],$receipt,19357);
    $max['reconciled_max_child_sha256']=$pin;$max['state']='confirmed';$max['receipt']=$receipt;
    unset($max);
    hook_need($state===$tail[0], 'tv1582_max_confirmation_changed_stop');
    if (count($tail)===1) return $state;
    hook_need(in_array(count($tail),[5,6],true) && $telegram!==null,'tv1582_tg_outcome_unresolved_stop');
    $start=$tail[1]['posts'][$tgKey]??[];
    $plan=$start['plan']??[];$time=$start['edit_request_start_ms']??null;
    hook_need(is_array($plan) && array_keys($plan)===['platform','key','logical_id','message_id','publication_id','old_version_id',
            'token','post_url','photo_signature','text','update_text','monitor_price','price_link']
        && ($plan['platform']??null)==='telegram' && ($plan['key']??null)==='voyage-belek'
        && ($plan['logical_id']??null)==='commercial-voyage-belek-1582-v1' && ($plan['publication_id']??null)===378
        && ($plan['message_id']??null)==='147' && ($plan['old_version_id']??null)===18662
        && ($plan['post_url']??null)==='https://t.me/any_toour/147' && ($plan['update_text']??null)===true
        && ($plan['monitor_price']??null)===$base['posts'][$maxKey]['plan']['monitor_price']
        && ($plan['text']??null)===$telegram['text'] && ($plan['photo_signature']??null)===$telegram['photo_signature']
        && ($plan['token']??null)===$telegram['token'] && is_int($time) && $time>0,'tv1582_tg_plan_changed_stop');
    $tg=&$state['posts'][$tgKey];
    $tg=['state'=>'edit_started','plan'=>$plan,'edit_request_start_ms'=>$time];
    hook_need($state===$tail[1], 'tv1582_tg_start_changed_stop');
    $response=$tail[2]['posts'][$tgKey]['provider_response']??[];
    monitor_tv1582_telegram_response($response,$plan);
    $tg['provider_response']=$response;$tg['state']='provider_response_recorded';
    hook_need($state===$tail[2], 'tv1582_tg_response_changed_stop');
    $confirmed=count($tail)-2;
    $receipt=$tail[$confirmed]['posts'][$tgKey]['receipt']??[];$version=$receipt['version_id']??null;
    hook_need(is_int($version) && $version>18662,'tv1582_tg_confirmation_changed_stop');
    if (count($tail)===6) {
        $button=$tail[3]['posts'][$tgKey]['button_result']??[];
        hook_need(($button['state']??null)==='sent' && ($button['publication_id']??null)===378
            && ($button['version_id']??null)===$version && in_array($button['reason']??null,['observed_in_channel_update','verified'],true)
            && is_bool($button['reconcile_only']??null) && is_array($button['receipt']??null), 'tv1582_tg_button_changed_stop');
        $written=$button['receipt']['write_attempts']??null;
        hook_need($button['reason']==='observed_in_channel_update' ? $written===0 : ($written===1
            && ($button['receipt']['button_verified']??null)===true && ($button['receipt']['content_preserved']??null)===true),
            'tv1582_tg_button_changed_stop');
        $tg['button_result']=$button;
        hook_need($state===$tail[3], 'tv1582_tg_button_changed_stop');
    }
    monitor_tv1582_post_receipt($plan,$receipt,$version);
    $tg['state']='confirmed';$tg['receipt']=$receipt;
    hook_need($state===$tail[$confirmed], 'tv1582_tg_confirmation_changed_stop');
    unset($tg);
    $state['complete']=true;
    hook_need($state===$tail[$confirmed+1], 'tv1582_tg_completion_changed_stop');
    return $state;
}

function monitor_tv1582_child_evidence(string $raw): array {
    $op='commercial-monitor-price-h1582-090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
    $pin='faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059';
    hook_need(str_ends_with($raw,"\n"),'tv1582_child_incomplete_stop');
    $lines=explode("\n",substr($raw,0,-1));
    hook_need(count($lines)>=4 && hash('sha256',implode("\n",array_slice($lines,0,4))."\n")===$pin,'tv1582_child_prefix_changed_stop');
    hook_need(in_array(count($lines),[4,5,9,10],true),'tv1582_tg_outcome_unresolved_stop');
    $base=json_decode($lines[3],true,64,JSON_THROW_ON_ERROR);
    hook_need(($base['operation']??null)===$op && ($base['manifest_hash']??null)==='7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770','tv1582_manifest_changed_stop');
    $tail=array_map(static fn(string $line):array=>json_decode($line,true,64,JSON_THROW_ON_ERROR),array_slice($lines,4));
    $context=null;
    if (count($tail)>1) {
        $version=$tail[count($tail)-1]['posts']['telegram:voyage-belek']['receipt']['version_id']??null;
        hook_need(is_int($version),'tv1582_tg_confirmation_changed_stop');
        $context=monitor_tv1582_telegram_context($base,$version);
    }
    $last=monitor_tv1582_child_transitions($base,$tail,$pin,$context);
    if (($last['complete']??false)===true) {
        $binding=$last['feed_binding']+['operation'=>$op,'manifest_hash'=>$last['manifest_hash']];
        monitor_price_confirmed_journal($last,$binding,monitor_price_time($last['monitor_snapshot']['generatedAt']));
    }
    return $last;
}

function monitor_tv1582_retained_child_hash(string $raw): string {
    return hash('sha256',$raw);
}

/** Independently confirm the scope of the old partial write before releasing the global pending slot. */
function monitor_tv1582_verify_partial(array $child,ChannelPostRegistryService $registry): void {
    $max=$registry->publication(380);$telegram=$registry->publication(378);
    hook_need(is_array($max)&&is_array($telegram)
        && ($max['project_key']??null)==='anytour' && ($telegram['project_key']??null)==='anytour'
        && ($max['platform']??null)==='max' && ($telegram['platform']??null)==='telegram'
        && ($max['state']??null)==='sent' && ($telegram['state']??null)==='sent',
        'tv1582_superseded_registry_changed_stop');
    $plan=$child['posts']['max:voyage-belek']['plan'];
    $record=substr(MONITOR_TV1582_OPERATION,-64);
    hook_need((int)$max['publication_id']===380 && (int)$max['version_id']===19357
        && $max['external_message_id']===$plan['message_id'] && $max['snapshot']['text']===$plan['text']
        && ($max['snapshot']['post_url']??null)===$plan['post_url']
        && ($max['snapshot']['metadata']['monitor_price_record_id']??null)===$record
        && (int)$telegram['publication_id']===378 && (int)$telegram['version_id']===18662
        && $telegram['external_message_id']==='147'
        && ($telegram['snapshot']['post_url']??null)==='https://t.me/any_toour/147'
        && ($telegram['snapshot']['metadata']['monitor_price_record_id']??null)!==$record,
        'tv1582_superseded_registry_changed_stop');

    $response=ChannelPostApiTransport::buttonRequest('max','GET','/messages/'.$plan['message_id'],[],null);
    hook_need(empty($response['transport_error']) && (int)($response['http']??0)===200
        && is_array($response['data']??null),'tv1582_superseded_max_read_failed_stop');
    $snapshot=ChannelPostIncomingAdapter::maxSnapshot($response['data']);
    $image=$snapshot['attachments'][0]??[];
    hook_need(($snapshot['post_url']??null)===$plan['post_url'] && ($snapshot['text']??null)===$plan['text']
        && count($snapshot['attachments']??[])===1
        && ($image['provider']??'').':'.($image['photo_id']??'')===$plan['photo_signature']
        && ChannelPostIncomingAdapter::containsOnlyButton($snapshot,ChannelPostButtonTransport::buttonUrl($max),$max['channel']['button_text']),
        'tv1582_superseded_max_changed_stop');
}

/** Called only by the regular admitted collector after the existing pending gate has stopped it. */
function monitor_tv1582_finish_pending(array &$state, $lock, array $history, string $installed, array &$out,
    ?callable $checkWindow=null,?string $nativeRun=null): bool {
    $stage = monitor_tv1582_history_stage($history);
    if ($stage === null) return false;
    $run = $nativeRun??getenv('ANYTOUR_MONITOR_COLLECTOR_RUN_ID');
    hook_need(is_string($run) && !isset($history['attempted_runs']['run:'.$run])
        && !in_array($run, ['46557339098','46723587368','46922152326'], true), 'tv1582_original_run_replay_stop');
    $op = 'commercial-monitor-price-h1582-090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
    $path = '/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl';
    $childRaw = hook_read($path);
    $child = monitor_tv1582_child_evidence($childRaw);
    $startedHere=false;
    if ($stage === 'post_started') {
        foreach (['hotel-posts-max.xml','hotel-posts-telegram.xml','hotel-posts-all.xml'] as $name) {
            monitor_tv1582_feed_before($name, hook_read(getcwd().'/feed/'.$name, 4000000));
            monitor_tv1582_feed_before($name, hook_get('https://app.anytoour.ru/feed/'.$name));
        }
        if (($child['complete'] ?? false) !== true) {
            monitor_tv1582_telegram_before();
            $fresh = hook_measure($out, 'recovery_monitor_read', static fn() => monitor_tv1582_saved_snapshot());
            $rows = json_decode(gzdecode(base64_decode(HOOK_ROSTER_GZIP_B64, true)), true, 64, JSON_THROW_ON_ERROR)['rows'];
            $matches = array_values(array_filter($rows, static fn(array $row): bool => $row['tourvisor_hotel_id'] === 1582));
            hook_need(count($matches) === 1, 'tv1582_roster_changed_stop');
            ob_start();
            try { require_once getcwd().'/config.php'; require_once getcwd().'/services/ChannelPostRuntime.php'; }
            finally { ob_end_clean(); }
            $registry = new ChannelPostRegistryService(ConversationDb::connection());
            $latest=monitor_price_observation($fresh,1582,time());
            if($latest['record_id']!==substr(MONITOR_TV1582_OPERATION,-64)){
                hook_need(count($child['posts'])===1 && empty($child['complete']), 'tv1582_tg_outcome_unresolved_stop');
                hook_measure($out,'recovery_partial_readback',static fn()=>monitor_tv1582_verify_partial($child,$registry));
                hook_need(hook_read($path)===$childRaw && hook_runtime()===$installed,'tv1582_superseded_state_changed_stop');
                $proof=['replacement_record'=>$latest['record_id'],'child_sha256'=>monitor_tv1582_retained_child_hash($childRaw),
                    'max_version'=>19357,'telegram_version'=>18662];
                $held=monitor_tv1582_hold_superseded($history['tv1582'],$proof,time());
                hook_append($lock,$held);$state=$held;
                $out['reconciled_prior_collector']=['collector_run_id'=>MONITOR_TV1582_RUN,'operation'=>$op,
                    'state'=>'interrupted_superseded','held_hotel_id'=>1582,'updated_pairs'=>0];
                return true;
            }
            monitor_tv1582_require_original_minimum($fresh);
            $raw = monitor_tv1582_original_manifest($matches[0], $child, $registry, time());
            hook_need(hook_runtime() === $installed, 'hook_runtime_changed');
            $constants = ['EXPECTED_INSTALLED_SHA'=>$installed, 'APPROVED_UPDATE_OPERATION'=>$op, 'APPROVED_UPDATE_TOURVISOR_ID'=>1582,
                'APPROVED_UPDATE_HOTEL_ID'=>1582, 'APPROVED_UPDATE_KEY_B64'=>base64_encode('voyage-belek'),
                'APPROVED_UPDATE_LOGICAL_B64'=>base64_encode('commercial-voyage-belek-1582-v1'), 'APPROVED_MANIFEST_SHA256'=>hash('sha256',$raw),
                'MANIFEST_BASE64'=>base64_encode($raw), 'APPROVED_TV1582_MAX_RECOVERY'=>true,
                'APPROVED_TV1582_FRESH_SNAPSHOT_B64'=>base64_encode(json_encode($fresh, JSON_THROW_ON_ERROR))];
            $failure = null;
            if($checkWindow!==null)$checkWindow();
            try {
                hook_measure($out, 'post_edit', static function () use ($constants, &$failure) {
                    return hook_child(base64_decode(HOOK_EDITOR_B64, true), $constants, $failure);
                });
                $startedHere=true;
            } catch (Throwable $error) {
                if ($failure !== null) $out['tv1582_recovery_child_failure'] = $failure;
                throw $error;
            }
            $child = monitor_tv1582_child_evidence(hook_read($path));
        }
        hook_need(($child['complete'] ?? false) === true, 'tv1582_tg_outcome_unresolved_stop');
        hook_measure($out, 'recovery_monitor_read', static fn() => monitor_tv1582_saved_minimum());
    } else {
        hook_need(($child['complete'] ?? false) === true, 'tv1582_tg_outcome_unresolved_stop');
    }
    if ($stage !== 'feed_completed') {
        if($checkWindow!==null&&!$startedHere)$checkWindow();
        hook_need(hook_finish_feed($state, $lock, $installed, $out) === 'feed_completed', 'tv1582_feed_unresolved_stop');
        $history = monitor_tv1582_history_after($lock, $history);
    }
    $verified = hook_measure($out, 'recovery_feed_readback', static function () use ($history): array {
        $verified = [];
        foreach (monitor_tv1582_history_files($history) as $file) {
            $name = $file['name'];
            hook_need(hash('sha256', hook_read(getcwd().'/feed/'.$name, 4000000)) === $file['sha256']
                && hash('sha256', hook_get('https://app.anytoour.ru/feed/'.$name)) === $file['sha256'], 'tv1582_feed_readback_stop');
            $verified[$name] = $file['sha256'];
        }
        return $verified;
    });
    $state = monitor_tv1582_close_cycle($history, time(), $verified);
    hook_append($lock, $state);
    $out['reconciled_prior_collector'] = ['collector_run_id'=>'46557339098', 'native_readback_run'=>'46723587368',
        'operation'=>$op, 'feed_operation'=>$state['completed'][1582]['feed_operation'], 'state'=>'interrupted_reconciled',
        'recovered_pairs'=>1, 'max_edit_attempts'=>0];
    return true;
}
