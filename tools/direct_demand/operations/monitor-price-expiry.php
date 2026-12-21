<?php
declare(strict_types=1);

require_once __DIR__.'/monitor-price-expiry-plan.php';
require_once __DIR__.'/monitor-price-expiry-transaction.php';

function delivery_expiry_rows(string $xml,string $file):array {
    monitor_price_require(strlen($xml)<=4000000&&!str_contains($xml,"\0")
        &&!preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$xml),'expiry_unsafe_input');
    $dom=new DOMDocument();
    monitor_price_require(@$dom->loadXML($xml,LIBXML_NONET),'expiry_parse');
    $count=['max'=>1330,'all'=>2919,'telegram'=>1589][$file];
    $nodes=(new DOMXPath($dom))->query('/yml_catalog/shop/offers/offer');
    monitor_price_require($nodes && $nodes->length===$count && $dom->getElementsByTagName('offer')->length===$count
        && preg_match_all('~<offer id="((?:max|tg)_[1-9][0-9]{0,8})">.*?</offer>~s',$xml,$m,PREG_SET_ORDER)===$count,
        'expiry_roster_changed');
    $out=[];
    foreach($nodes as $n=>$o){
        [$raw,$id]=$m[$n];
        monitor_price_require($o->getAttribute('id')===$id&&!isset($out[$id])
            &&($file==='all'||str_starts_with($id,$file==='max'?'max_':'tg_')),
            'expiry_duplicate_or_wrong_id');
        $out[$id]=$raw;
    }
    return $out;
}

/** Work from the exact roster and native classifications already used by the
 * writer. Unread, unavailable and awaiting replacement are not "no offers".
 */
function delivery_expiry_candidates(array $roster,array $entries,array $state,array $blocked):array {
    hook_need(count($roster)===1043&&count($entries)===count($roster),'expiry_roster');
    foreach(['holds','telegram_pending','xml_confirmed'] as $name){
        hook_need(!array_key_exists($name,$state)||is_array($state[$name]),'expiry_state');
    }
    $eligible=$seen=[];
    foreach($roster as $row){
        $tv=$row['tourvisor_hotel_id']??null;
        hook_need(is_int($tv)&&$tv>0&&!isset($seen[$tv])&&array_key_exists($tv,$entries)
            &&($row['feed_binding']['tourvisor_hotel_id']??null)===$tv,'expiry_identity');
        $seen[$tv]=true;
        if($entries[$tv]!==['deferred'=>'no_fresh_observation']
            ||in_array($tv,[630,1582,66860,68661,1589],true)
            ||array_key_exists($tv,$blocked)||array_key_exists($tv,$state['holds']??[])
            ||array_key_exists('tv'.$tv.'_hold',$state)||array_key_exists($tv,$state['telegram_pending']??[]))continue;
        $eligible[$tv]=$row;
    }
    return $eligible;
}

function delivery_expiry_mark_matches(array $mark,string $block):bool {
    hook_need(is_string($mark['record_id']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$mark['record_id'])===1
        &&(is_int($mark['price']??null)||is_float($mark['price']??null))
        &&is_string($mark['observed_at']??null),'expiry_bad_mark');
    $at=monitor_price_time($mark['observed_at']);
    $minute=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i');
    return str_contains($block,'<price>'.monitor_price_amount($mark['price']).'</price>')
        &&str_contains($block,'Цена найдена мониторингом '.$minute.' МСК.');
}

function delivery_expiry_render(array $before,array $eligible,array $state,int $now):array {
    $max=delivery_expiry_rows($before[EXPIRY_WRITE[0]],'max');
    $all=delivery_expiry_rows($before[EXPIRY_WRITE[1]],'all');
    $tg=delivery_expiry_rows($before[EXPIRY_FEEDS[0]],'telegram');
    hook_need(!array_diff_key($all,$max+$tg),'expiry_union');
    foreach($max as $id=>$row){
        hook_need(($all[$id]??null)===$row&&isset($tg['tg_'.substr($id,4)]),'expiry_mirror');
    }
    $diff=[];
    foreach($eligible as $tv=>$row){
        $id='max_'.$tv;
        hook_need(isset($max[$id]),'expiry_missing_row');
        $block=$max[$id];
        $change=monitor_price_max_expiry_plan($row['feed_binding'],$block,$all[$id],$now,$row['templates']['max']);
        if($change===null)continue;
        if(array_key_exists($tv,$state['xml_confirmed']??[])
            &&!delivery_expiry_mark_matches($state['xml_confirmed'][$tv],$block))continue;
        $diff[$block]=$change['after'];
    }
    $after=$before;
    if($diff){
        foreach(EXPIRY_WRITE as $file){
            $out=strtr($before[$file],$diff);
            hook_need(substr_count($out,'<price>')+count($diff)===substr_count($before[$file],'<price>')
                &&strtr($out,array_flip($diff))===$before[$file],'expiry_reverse');
            $after[$file]=$out;
        }
    }
    return [$after,count($diff)];
}

function delivery_expiry_permit(string $installed,Closure $permit):Closure {
    return static function()use($installed,$permit):int {
        $until=$permit();
        hook_need(hook_runtime()===$installed,'hook_native_runtime_changed');
        return $until;
    };
}

/** The collection timer also takes the journal non-blocking. Never wait on it
 * or start processing a newer collection using an older writer's receipt.
 */
function delivery_expiry_locked(array $receipt,Closure $run):void {
    $root='/var/www/anytoour/data/hotel-price-monitor';
    $path=$root.'/timer.lock';
    $id=delivery_expiry_identity($path);
    $lock=fopen($path,'rb');
    hook_need(is_resource($lock),'expiry_timer');
    try{
        hook_need(flock($lock,LOCK_SH|LOCK_NB),'expiry_timer_busy');
        $s=fstat($lock);
        hook_need($s&&$s['ino']===$id['ino']&&$s['dev']===$id['dev']&&delivery_expiry_identity($path)===$id,
            'expiry_timer_changed');
        $bytes=hook_read($root.'/last-collection.json',262144);
        hook_need(hash('sha256',$bytes)===$receipt['receipt_sha256'],'hook_native_receipt_changed');
        $run();
    }finally{fclose($lock);}
}

function delivery_expiry_run(array $roster,array $entries,array &$state,$lock,array &$out,
    array $receipt,string $installed,Closure $permit,int $cutoff):void {
    if(count($roster)!==1043||($out['feed55_admitted_pairs']??null)!==43
        ||($out['scanned_pairs']??0)!==count($roster)||!empty($out['bounded_pass_stopped'])
        ||!empty($out['channel_delivery']['xml_waiting_ids'])||isset($state['pending'])||isset($state['feed_batch'])
        ||isset($state['xml_pending'])||time()+90>=$cutoff)return;
    $eligible=delivery_expiry_candidates($roster,$entries,$state,$out['channel_delivery']['xml']['held']??[]);
    if(!$eligible)return;
    $before=[];
    foreach(delivery_expiry_paths()as $name=>$file)$before[$name]=hook_read($file,4000000);
    [$after,$count]=delivery_expiry_render($before,$eligible,$state,time());
    if(!$count||time()+60>=$cutoff)return;
    $check=delivery_expiry_permit($installed,$permit);
    delivery_expiry_locked($receipt,static function()use($before,$after,&$state,$lock,&$out,$receipt,$count,$check,$cutoff){
        delivery_expiry_commit($before,$after,$state,$lock,$out,$receipt['receipt_sha256'],$count,$check,$cutoff);
    });
}

/** Prepare a candidate terminal for a prior interrupted pass, without appending
 * it. Only the exact digest reconciliation may commit this and release the
 * barrier, in the same journal line. A new receipt is never the old attempt.
 */
function delivery_expiry_prior(array $state,array $receipt,array $attempted,int $now):array {
    $cycle=$state['nightly_cycle']??[];
    $intent=$state['xml_pending']??[];
    $old=$cycle['collector_run_id']??'';
    $sha=$cycle['native_receipt_sha256']??'';
    hook_need(($cycle['state']??null)==='started'&&($intent['kind']??null)==='max_expiry'
        &&monitor_hook_preflight_cycle_identity_valid(monitor_hook_preflight_cycle_identity($cycle))
        &&str_starts_with($old,'native-top500:')&&isset($attempted['run:'.$old])
        &&($cycle['budget_seconds']??null)===1800&&($cycle['finish_reserve_seconds']??null)===300
        &&$now>=monitor_price_time($cycle['started_at'])+1800
        &&preg_match('/\A[a-f0-9]{64}\z/D',$sha)===1&&($intent['receipt_sha256']??null)===$sha
        &&$receipt['receipt_sha256']!==$sha&&$receipt['collector_run_id']!==$old
        &&array_key_exists('pending',$state)&&$state['pending']===null&&!isset($state['feed_batch']),
        'expiry_prior_cycle');
    $state['nightly_cycle']['state']='budget_exhausted';
    $state['nightly_cycle']['finished_at']=gmdate('c',$now);
    $gate=monitor_hook_nightly_gate($state,$now,$receipt['collection_started_at'],$receipt['collector_run_id'],$attempted,$receipt);
    hook_need($gate['due'],'expiry_recovery_not_due');
    return $state;
}

function delivery_expiry_resume(array &$state,$lock,array &$out,array $receipt,array $attempted,
    string $installed,Closure $permit):void {
    $candidate=delivery_expiry_prior($state,$receipt,$attempted,time());
    $check=delivery_expiry_permit($installed,$permit);
    delivery_expiry_locked($receipt,static function()use(&$candidate,$lock,&$out,$check,$receipt){
        $until=$receipt['deadline']-300;
        delivery_expiry_authorize($check,$until,30);
        delivery_expiry_recover($candidate,$lock,$out,$check,$until);
    });
    $state=$candidate;
    $out['reconciled_xml_expiry']=$state['xml_expiry']['outcome'];
}
