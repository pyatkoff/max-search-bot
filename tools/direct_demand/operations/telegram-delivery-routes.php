<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-price-preview.php';
require_once __DIR__.'/monitor-price-contract.php';

/**
 * An approval always names the URL map and both reviewed lists.
 * It cannot be inferred from FEED55, an old receipt, a TVID or a MAX transfer.
 */
final class TelegramDeliveryRoutes
{
    private const MAP='0a65b3f998c90c2edfab188575af65ecf02f667979211cec356382d0b22c8eb5';
    public static function digest():string
    {
        return hash('sha256',implode("\n",['telegram:existing:caption:v1',self::MAP,
            TelegramPriceRoster::DIGEST,TelegramCopyRoster::DIGEST]));
    }
    public static function granted(array $handoff):bool
    {
        $prefix='PRICE_NATIVE_TELEGRAM ';
        $grants=array_values(array_filter(explode("\n",$handoff['body']??''),
            static fn($line)=>str_starts_with($line,$prefix)));
        if(!$grants)return false;
        tg279Need(($handoff['user']['login']??null)==='pyatkoff' && ($handoff['user']['id']??null)===226193297
            && $grants===[$prefix.self::digest()],'telegram_scope_changed_stop');
        return true;
    }
    public static function all():array
    {
        static $map=null;
        if($map!==null)return $map;
        $raw=defined('HOOK_TG_ROUTES')?gzdecode(base64_decode(HOOK_TG_ROUTES,true),150000)
            :file_get_contents(__DIR__.'/telegram-1589-routes.json');
        tg279Need(is_string($raw)&&hash('sha256',$raw)===self::MAP,'telegram_routes');
        $list=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        $scope=self::additional();
        $destinations=[];
        foreach($list as $tv=>$url){
            if(in_array($tv,TelegramPriceRoster::CONFLICTS,true))continue;
            tg279Need(is_int($tv)&&preg_match('~^https://t[.]me/(anytour|any_toour)/[1-9][0-9]*$~D',$url)===1
                && !isset($destinations[$url]) && (!isset($scope[$tv])||$scope[$tv]['url']===$url),'telegram_collision');
            $destinations[$url]=true;
        }
        tg279Need(count($list)===1589 && count($destinations)===1581 && array_diff_key($scope,$list)===[],'telegram_catalogue');
        return $map=$list;
    }
    /** The sealed map remains the only source of template addresses and write grants. */
    public static function publicMap():array
    {
        if(!defined('PRICE_TG_ORIGINALS'))return self::all();
        static $map=null;
        if($map!==null)return $map;
        $next=self::all();
        foreach(PRICE_TG_ORIGINALS as $tv=>[$copy,$original]){
            $url='https://t.me/any_toour/'.$original;
            tg279Need(($next[$tv]??null)==='https://t.me/anytour/'.$copy && !in_array($url,$next,true)
                && !in_array($tv,TelegramPriceRoster::CONFLICTS,true),'telegram_original');
            $next[$tv]=$url;
        }
        return $map=$next;
    }
    /** Traffic and confirmations belong to the exact public ad destination. */
    public static function adRoute(int $tv,string $url):bool
    {
        return !in_array($tv,TelegramPriceRoster::CONFLICTS,true) && (self::publicMap()[$tv]??null)===$url;
    }
    public static function primaryActivity(array $activity,array $roster):array
    {
        $direct=[];
        foreach($roster as $spec){
            $tv=$spec['tourvisor_hotel_id'];
            if(isset($activity[$tv]) && self::adRoute($tv,$spec['posts']['telegram']))$direct[$tv]=true;
        }
        return array_intersect_key($activity,$direct);
    }
    public static function additional():array
    {
        $x=TelegramPriceRoster::all()+TelegramCopyRoster::all();
        tg279Need(count($x)===756 && !array_intersect_key($x,array_flip(TelegramPriceRoster::CONFLICTS)),'telegram_overlap');
        return $x;
    }
    /** The driver has already verified the full body and header against the live renderer. */
    public static function projection(string $raw,string $revision):array
    {
        tg279Need(preg_match('/^[0-9a-f]{64}$/D',$revision)===1 && strlen($raw)<4000001
            && !preg_match('~<!\s*(?:DOCTYPE|ENTITY)\b~i',$raw),'telegram_document');
        $doc=new DOMDocument();
        tg279Need($doc->loadXML($raw,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING) && !$doc->doctype,'telegram_document');
        $out=[];$map=self::publicMap();
        foreach($doc->getElementsByTagName('offer') as $o){
            $id=$o->getAttribute('id');
            if(str_starts_with($id,'max_'))continue;
            tg279Need(preg_match('/^tg_([1-9][0-9]*)$/D',$id,$match)===1,'telegram_row');
            $tv=(int)$match[1];
            $links=$o->getElementsByTagName('url');
            $amt=$o->getElementsByTagName('price');
            $ds=$o->getElementsByTagName('description');
            tg279Need(!isset($out[$tv]) && $links->length===1 && $ds->length===1 && $amt->length<2,'telegram_duplicate');
            $block=TelegramPricePreview::terms($ds->item(0)->textContent,$amt->length===1);
            $url=$links->item(0)->textContent;
            tg279Need(($map[$tv]??null)===$url,'telegram_destination_changed');
            $price=null;
            if($amt->length){
                $number=$amt->item(0)->textContent;
                tg279Need(!in_array($tv,TelegramPriceRoster::CONFLICTS,true)
                    && preg_match('/^[1-9][0-9]*(?:\.[0-9]{1,2})?$/D',$number)===1,'telegram_amount');
                $price=str_contains($number,'.')?(float)$number:(int)$number;
            }
            $out[$tv]=compact('id','url','revision','price','block');
        }
        ksort($out,SORT_NUMERIC);
        $active=array_diff_key($map,monitor_price_owner_excluded());
        tg279Need((count($out)===count($map)&&!array_diff_key($map,$out))||(count($out)===count($active)&&!array_diff_key($active,$out)),'telegram_incomplete');
        return $out;
    }

    /** Rotate through the oldest, largest change and active posts. No extra eligibility. */
    public static function order(array $queue,array $activity,array $deltas=[]):array
    {
        $rank=array_intersect_key($activity,$queue);
        $moves=array_intersect_key($deltas,$queue);
        arsort($moves,SORT_NUMERIC);
        $out=[];
        foreach($queue as $tv=>$v){
            if(isset($out[$tv]))continue;
            $out[$tv]=$v;
            foreach(['moves','rank'] as $name){
                if($name==='moves')$list=&$moves;
                else $list=&$rank;
                while(($take=key($list))!==null){
                    next($list);
                    if(isset($out[$take]))continue;
                    $out[$take]=$queue[$take];break;
                }
                unset($list);
            }
        }
        return $out;
    }

    /** A finished edit of the original is not an edit of its distinct ad copy.
     * Only accept the exact confirmed original under the same journal lock. */
    public static function originalProof(array $s,array $state,string $origin,array $minimum,array $child):?string
    {
        $tv=$minimum['tourvisor_hotel_id']??null;
        $mark=$state['telegram_confirmed'][$tv]??null;
        if(!is_int($tv) || !is_array($mark) || $s!==(TelegramCopyRoster::all()[$tv]??null)
            || isset($s['hold']) || $s['url']===$origin || monitor_hook_telegram_redirect($tv)!==[$origin,$s['url']]
            || !preg_match('~^https://t.me/any_toour/([1-9][0-9]*)$~D',$origin,$m)
            || !isset($minimum['record_id'],$minimum['observed_at'],$minimum['price'])
            || isset($state['telegram_pending'][$tv]) || isset($state['telegram_verify'][$tv])
            || ($child['complete']??false)!==true || isset($child['terminal'])
            || ($child['operation']??null)!==monitor_price_operation($minimum)
            || !is_array($child['posts']??null) || count($child['posts'])!==1)return null;
        $post=array_values($child['posts'])[0];
        $receipt=$post['receipt']??[];
        if(($post['state']??null)!=='confirmed' || ($receipt['platform']??null)!=='telegram'
            || ($receipt['existing_message_reused']??null)!==true || ($receipt['body_photo_button_verified']??null)!==true
            || ($receipt['message_id']??null)!==$m[1] || ($receipt['post_url']??null)!==$origin
            || !is_int($receipt['publication_id']??null) || $receipt['publication_id']<=0
            || !is_int($receipt['version_id']??null) || !is_int($receipt['previous_version_id']??null)
            || $receipt['version_id']<=$receipt['previous_version_id'])return null;
        foreach(['record_id','observed_at','price'] as $field){
            if(($receipt['monitor_price'][$field]??null)!==$minimum[$field]
                || ($mark[$field]??null)!==$minimum[$field])return null;
        }
        return tg279Hash($child);
    }

    /** Ephemeral evidence from delivery_legacy_scope, never a saved Telegram receipt. */
    public static function maxOnlyMatches(array $s,array $state,array $proof,array $price):bool
    {
        $tv=$s['tv'];$h=$state['holds'][$tv]??null;$p=$proof['minimum']??null;
        $ready=$state['ready_cycle']??null;
        $readyActive=is_array($ready)&&($ready['state']??null)==='started'
            &&is_array($ready['receipt']??null)&&($proof['receipt']??null)===($ready['receipt']['receipt_sha256']??null)
            &&function_exists('price_ready_pass_matches')&&price_ready_pass_matches($state,$ready['receipt']);
        $digest=$readyActive?$ready['receipt']['receipt_sha256']:($state['nightly_cycle']['native_receipt_sha256']??null);
        return defined('PRICE_TG_ADS_ENABLED') && PRICE_TG_ADS_ENABLED===true
            && (TelegramCopyRoster::all()[$tv]??null)===$s && !isset($s['hold'])
            && !in_array($tv,[630,1582,66860,68661],true) && is_array($h) && is_array($p)
            && !isset($state['pending']) && !isset($state['feed_batch']) && !isset($state['xml_pending'])
            && !isset($state['tv'.$tv.'_hold']) && !isset($state['telegram_pending'][$tv]) && !isset($state['telegram_verify'][$tv])
            && ($readyActive||($state['nightly_cycle']['state']??null)==='started') && is_string($digest)
            && preg_match('/^[a-f0-9]{64}$/D',$digest)===1 && ($proof['receipt']??null)===$digest
            && ($h['reason']??null)==='unconfirmed_provider_attempt_unchanged'
            && is_string($h['operation']??null) && ($state['completed'][$tv]['operation']??null)!==$h['operation']
            && ($proof['hold_hash']??null)===tg279Hash($h) && is_int($proof['at']??null) && $proof['at']>0
            && is_string($proof['origin']??null) && monitor_hook_telegram_redirect($tv)===[$proof['origin'],$s['url']]
            && $proof['origin']!==$s['url'] && ($p['tourvisor_hotel_id']??null)===$tv
            && isset($p['price'],$p['record_id'],$p['observed_at'])
            && $p['price']===($price['price']??null) && $p['record_id']===($price['record_id']??null)
            && $p['observed_at']===($price['observed_at']??null) && delivery_distinct_observation($h,$proof['at'],$p);
    }

    /** Skip only a newer observation of an unchanged, recently confirmed public caption.
     * The timestamp is the sole ignored visible field. Do not advance the receipt or
     * infer confirmation for a previous refusal, historical mark or different route. */
    public static function sameFreshTerms(array $s,?array $prior,array $next,int $now):bool
    {
        if($prior===null || ($prior['tv']??null)!==$s['tv'] || ($prior['mid']??null)!==$s['mid']
            || ($prior['state']??null)!==($s['cid']===10?'confirmed':'verified')
            || ($s['cid']===6 && ($prior['url']??null)!==$s['url'])
            || ($prior['record_id']??null)===($next['record_id']??null)
            || !is_string($prior['record_id']??null) || !preg_match('/^[a-f0-9]{64}$/D',$prior['record_id'])
            || !is_string($prior['terms_sha256']??null) || !is_string($prior['observed_at']??null)
            || !is_string($next['observed_at']??null) || !is_string($next['block']??null))return false;
        $previous=tg279Epoch($prior['observed_at']);
        $current=tg279Epoch($next['observed_at']);
        if($now-$previous<0 || $now-$previous>=86400 || $current<=$previous || $current>$now)return false;
        $local=static fn(int $at):string=>(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i');
        $suffix=static fn(int $at):string=>"\nЦена найдена мониторингом ".$local($at)." МСК. Стоимость и наличие могут измениться.";
        $tail=$suffix($current);
        if(!str_ends_with($next['block'],$tail))return false;
        $old=substr($next['block'],0,-strlen($tail)).$suffix($previous);
        return hash('sha256',$old)===$prior['terms_sha256'];
    }

    /** Retain only destination IDs. The next pass *must* load a new, matched pair of XMLs. */
    public static function reconcile(array $snapshot,array $telegram,array $all,array $ads,array $state,int $now,array $maxOnly=[],array $refusals=[]):array
    {
        $items=array_column($snapshot['items'],'tourvisorHotelId');
        $map=self::publicMap();$active=array_diff_key($map,monitor_price_owner_excluded());
        $validProjection=(count($telegram)===count($map)&&!array_diff_key($map,$telegram))||(count($telegram)===count($active)&&!array_diff_key($active,$telegram));
        tg279Need(count($items)===1589 && count($snapshot['items'])===1589 && $validProjection
            && $telegram===$all && !array_diff_key($map,array_flip($items)),'telegram_catalogue');
        $scope=self::additional();
        $fresh=$held=$pending=$done=$empty=$unchanged=$unread=[];
        $old=$ads['waiting']??[];
        tg279Need(is_array($old)&&array_is_list($old)&&count(array_unique($old))===count($old),'telegram_waiting');
        foreach($old as $tv)tg279Need(is_int($tv)&&isset($scope[$tv]),'telegram_queue_scope');
        $lookup=array_column($snapshot['items'],null,'tourvisorHotelId');
        foreach($scope as $tv=>$s){
            if(isset(monitor_price_owner_excluded()[$tv]))continue;
            if(isset($ads['pending'][$tv])){$pending[]=$tv;continue;}
            // Old pending intents remain verifiable, but only the original's own queue may edit it.
            if($s['url']!==$map[$tv]){$held[]=$tv;continue;}
            if(isset($s['hold'])||array_key_exists($tv,$ads['held'])||isset($state['tv'.$tv.'_hold'])
                || isset($state['telegram_pending'][$tv]) || isset($state['telegram_verify'][$tv])
                || (array_key_exists($tv,$state['holds']??[]) && !isset($maxOnly[$tv]))){$held[]=$tv;continue;}
            $prior=$ads['confirmed'][$tv]??$ads['previous'][$tv]??null;
            try{
                $o=TelegramPricePreview::checkFeeds($s,$lookup[$tv],$telegram[$tv],$all[$tv],
                    $snapshot['revision'],$snapshot['generatedAt'],$now);
                if(!$o){if(($lookup[$tv]['state']??null)==='unread')$unread[]=$tv;else $empty[]=$tv;continue;}
                tg279PlainRoom($o['roomType']);
                if(array_key_exists($tv,$state['holds']??[])){
                    $price=tg279Price($tv,$o,$snapshot['generatedAt'],$now)+['price'=>$o['price']];
                    tg279Need(self::maxOnlyMatches($s,$state,$maxOnly[$tv],$price),'legacy_copy');
                }
                if(($prior['record_id']??null)===$o['recordId']){
                    tg279Need(($prior['tv']??null)===$tv && ($prior['mid']??null)===$s['mid']
                        && ($prior['state']??null)===($s['cid']===10?'confirmed':'verified')
                        && ($prior['terms_sha256']??null)===hash('sha256',$telegram[$tv]['block']),'telegram_mark');
                    $done[]=$tv;continue;
                }
                if(!isset($refusals[$tv]) && self::sameFreshTerms($s,$ads['confirmed'][$tv]??null,
                    tg279Price($tv,$o,$snapshot['generatedAt'],$now),$now)){$unchanged[]=$tv;continue;}
                $fresh[$tv]=$lookup[$tv];
            }catch(RuntimeException|TypeError $e){$held[]=$tv;}
        }
        $waiting=array_keys(array_intersect_key(array_flip($old),$fresh)+$fresh);
        tg279Need(count($waiting)+count($pending)+count($held)+count($done)+count($empty)+count($unchanged)+count($unread)===count(array_diff_key($scope,monitor_price_owner_excluded())),'telegram_count');
        return compact('waiting','pending','held','done','empty','fresh','unchanged','unread');
    }
}
