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

    /** A held native pair can have a separately confirmed ad copy. Repeat the
     * original read-only classification from the fixed roster and its child.
     * This does not release the pair or permit editing either original post. */
    private static function maxBlankAllowed(array $s,array $state):bool
    {
        $id=$s['tv'];$h=$state['holds'][$id]??null;
        $prior=$state['telegram_ads']['confirmed'][$id]??null;
        $receipt=$state['ready_cycle']['receipt']??null;
        if(($h['reason']??null)!=='unconfirmed_provider_attempt_unchanged'
            || !is_string($h['operation']??null) || !preg_match('/^commercial-monitor-price-h'.$id.'-[a-f0-9]{64}$/D',$h['operation'])
            || ($s['group']??null)!=='moved' || $s['cid']!==6 || (TelegramCopyRoster::all()[$id]??null)!==$s
            || !in_array($prior['state']??null,['verified','withdrawn'],true) || ($prior['platform']??null)!=='telegram'
            || ($prior['url']??null)!==$s['url'] || ($prior['publication_id']??null)!==$s['publication']
            || ($prior['tv']??null)!==$id || ($prior['mid']??null)!==$s['mid']
            || !is_int($prior['at']??null) || !is_string($prior['observed_at']??null)
            || !price_ready_pass_sha($prior['record_id']??null) || !price_ready_pass_sha($prior['binding_sha256']??null)
            || ($prior['state']==='withdrawn' && ($prior['max_hold']??null)!==tg279Hash($h))
            || ($receipt['kind']??null)!=='ready-generation-v2' || !price_ready_pass_matches($state,$receipt)
            || ($receipt['admit_until']??0)<=time() || !is_int($receipt['source_epoch']??null)
            || $receipt['source_epoch']>time() || intdiv($prior['at'],1000)>=$receipt['source_epoch']
            || !function_exists('price_minima_roster') || !function_exists('delivery_legacy_scope'))return false;
        static $roster=null;
        $roster??=array_column(price_minima_roster(false)[0],null,'tourvisor_hotel_id');
        $row=$roster[$id]??null;$origin=$row['posts']['telegram']??null;
        if(!is_string($origin) || !preg_match('~^https://t[.]me/any_toour/[1-9][0-9]*$~D',$origin)
            || monitor_hook_transferred_telegram_target($id)!==[$origin,$s['url'],$s['publication'],$s['mid']])return false;
        // The child must bind to the exact sealed original, before or after
        // its single signed feed redirect. No partial or mixed operation fits.
        $at=delivery_legacy_scope($state,$row,$receipt,static fn($r)=>monitor_hook_apply_telegram_redirect($r));
        return $at!==null && $at<tg279Epoch($prior['observed_at'])
            && tg279Epoch($prior['observed_at'])<=intdiv($prior['at'],1000)
            && substr($h['operation'],-64)!==$prior['record_id'];
    }

    /** Removal and restoration belong to the exact verified destination. */
    public static function blankAllowed(array $s,array $state):bool
    {
        $id=$s['tv'];$ads=$state['telegram_ads']??[];
        if(($ads['scope']??null)!==self::digest() || ($ads['baseline'][$id]??null)===null
            || (self::additional()[$id]??null)!==$s || isset($s['hold']) || !self::adRoute($id,$s['url'])
            || isset(monitor_price_owner_excluded()[$id]) || in_array($id,[630,1582,66860,68661],true)
            || isset($state['pending']) || isset($state['feed_batch']) || isset($state['xml_pending'])
            || array_key_exists('tv'.$id.'_hold',$state))return false;
        foreach(['held','pending'] as $name)if(array_key_exists($id,$ads[$name]??[]))return false;
        foreach(['telegram_pending','telegram_verify','telegram_withdrawal'] as $name)
            if(array_key_exists($id,$state[$name]??[]))return false;
        if(array_key_exists($id,$state['holds']??[])){
            if(!self::maxBlankAllowed($s,$state))return false;
        }elseif(isset($ads['confirmed'][$id]['max_hold']))return false;
        return !array_key_exists($id,$ads['declined']??[])
            || (class_exists(TelegramDelivery::class,false) && TelegramDelivery::closedRefusal($s,$state));
    }
    /** Match the exact public ID set for this renderer. Keep the sealed catalogue and grants intact. */
    private static function completeProjection(array $map,array $rows):bool
    {
        $extended=defined('PRICE_TG_EXCLUSION47');
        $owner5=defined('PRICE_TG_EXCLUSION5');
        if($owner5&&!$extended)return false;
        $excluded=$owner5?monitor_price_owner_excluded():($extended?monitor_price_excluded47():monitor_price_previous_excluded());
        $active=array_diff_key($map,$excluded);
        if(defined('PRICE_TG_HIDE_CONFLICTS')){
            $active=array_diff_key($active,array_flip(TelegramPriceRoster::CONFLICTS));
            if(count($active)!==($owner5?1292:($extended?1297:1343)))return false;
        }elseif(count($rows)===count($map)&&!array_diff_key($map,$rows))return true;
        return count($rows)===count($active)&&!array_diff_key($active,$rows);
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
        tg279Need(self::completeProjection($map,$out),'telegram_incomplete');
        return $out;
    }

    /** Reserve every fifth eligible turn for a newer displayed minute.
     * Keep the first turn and protected slots fixed. Reuse free capacity
     * in either direction. No state, receipt or edit permission is created. */
    public static function clockTurns(array $queue,array $clocks,array $protected=[]):array
    {
        if(!$queue || !$clocks)return $queue;
        $first=array_key_first($queue);
        $protected[$first]=true;
        $free=array_diff_key($queue,$protected);
        $times=array_intersect_key($clocks,$free);
        if(!$times)return $queue;
        asort($times,SORT_NUMERIC);
        $rest=array_diff_key($free,$times);
        $result=[];
        $turn=isset($clocks[$first])?0:1;
        foreach($queue as $id=>$item){
            if(isset($free[$id])){
                if($times && (!$rest || $turn>=4)){
                    $id=array_key_first($times);unset($times[$id]);$turn=0;
                }else{
                    $id=array_key_first($rest);unset($rest[$id]);++$turn;
                }
            }
            $result[$id]=$queue[$id];
        }
        return $result;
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
            || ($child['operation']??null)!==delivery_current_original_operation($state,$minimum)
            || !is_array($child['posts']??null) || count($child['posts'])!==1)return null;
        $post=array_values($child['posts'])[0];
        $receipt=$post['receipt']??[];
        if(($post['state']??null)!=='confirmed' || ($receipt['platform']??null)!=='telegram'
            || ($receipt['existing_message_reused']??null)!==true || ($receipt['body_photo_button_verified']??null)!==true
            || ($receipt['message_id']??null)!==$m[1] || ($receipt['post_url']??null)!==$origin
            || !is_int($receipt['publication_id']??null) || $receipt['publication_id']<=0
            || !is_int($receipt['version_id']??null) || !is_int($receipt['previous_version_id']??null)
            || $receipt['version_id']<=$receipt['previous_version_id'])return null;
        if(isset($child['telegram_reselection']) && monitor_price_reselection_terminal($child,$tv,$minimum['record_id'],$origin,$receipt['publication_id'])===null)return null;
        foreach(['record_id','observed_at','price'] as $field){
            if(($receipt['monitor_price'][$field]??null)!==$minimum[$field]
                || ($mark[$field]??null)!==$minimum[$field])return null;
        }
        return tg279Hash($child);
    }

    /** Only the reviewed, distinct @anytour copies. The key is never a grant.
     * Each caller must verify both children and the current READY observation. */
    private const PARTIAL_COPIES=[
        240=>[22,501,3683,false],497=>[597,1057,3761,false],1421=>[552,1076,3816,false],
        1649=>[369,882,3919,true],1716=>[371,1250,3921,true],2436=>[670,1309,4296,true],
        28326=>[347,967,3896,false],
    ];

    public static function partialTarget(int $tv):bool
    {
        return isset(self::PARTIAL_COPIES[$tv])&&!isset(monitor_price_owner_excluded()[$tv]);
    }

    /** Called only after common receipt, hold, observation and redirect checks.
     * A partial operation never becomes a copy receipt. Reopen BOTH operations
     * from the writer journal on admission and again before recording intent. */
    private static function partialMatches(array $s,array $state,array $proof,array $receipt):bool
    {
        $tv=$s['tv'];$h=$state['holds'][$tv];$ads=$state['telegram_ads']??[];
        $m=$proof['minimum'];$binding=$proof['copy_binding']??null;
        if(!self::partialTarget($tv)||!is_array($binding)||!price_ready_pass_sha($proof['original_sha']??null)
            ||($h['reason']??null)!=='partial_write_or_readback_unavailable'
            ||($receipt['kind']??null)!=='ready-generation-v2'||($receipt['admit_until']??0)<=time()
            ||($receipt['source_epoch']??0)<=$proof['at']||$receipt['source_epoch']>time()
            ||($ads['scope']??null)!==self::digest()||!array_key_exists('pending',$state)
            ||array_key_exists('tv'.$tv.'_hold',$state)||array_key_exists($tv,$state['telegram_withdrawal']??[])
            ||array_key_exists($tv,$state['telegram_pending']??[])||array_key_exists($tv,$state['telegram_verify']??[])
            ||array_key_exists($tv,$ads['pending']??[])||array_key_exists($tv,$ads['declined']??[])
            ||(($ads['held'][$tv]??null)!=='native_holds'
                && (array_key_exists($tv,$ads['held']??[])||!is_array($ads['confirmed'][$tv]??null))))return false;
        [$old,$mid,$pub,$mixed]=self::PARTIAL_COPIES[$tv];
        $origin='https://t.me/any_toour/'.$old;$url='https://t.me/anytour/'.$mid;
        if($s['group']!=='moved'||$s['cid']!==6||$s['mid']!==$mid||$s['publication']!==$pub||$s['url']!==$url
            ||$s['previous_price']!==($tv===240)||$proof['origin']!==$origin||!self::adRoute($tv,$url)
            ||monitor_hook_transferred_telegram_target($tv)!==[$origin,$url,$pub,$mid]
            ||($binding['tourvisor_hotel_id']??null)!==$tv||($binding['posts']['telegram']??null)!==$origin
            ||($binding['offer_ids']['telegram']??null)!=='tg_'.$tv||($binding['destinations']['telegram']??null)!==$origin
            ||preg_match('/\Acommercial-monitor-price-h'.$tv.'-[0-9a-f]{64}\z/D',$h['operation'])!==1
            ||!price_ready_pass_sha($m['record_id']))return false;
        $partial=hook_journal($h['operation']);
        $current=hook_journal(delivery_current_original_operation($state,$m));
        if(!$partial||!$current||delivery_independent_original_proof($tv,$h,$partial)!==$proof['at']
            ||self::originalProof($s,$state,$origin,$m,$current)!==$proof['original_sha'])return false;
        $redirected=$binding;$redirected['destinations']['telegram']=$url;
        foreach([$partial,$current] as $child)
            if(!in_array($child['feed_binding']??null,[$binding,$redirected],true))return false;
        $post=array_values($current['posts'])[0];$r=$post['receipt'];$plan=$post['plan']??[];
        if($r['publication_id']===$pub||($r['monitor_price']['tourvisor_hotel_id']??null)!==$tv
            ||($r['price_link_verified']??null)!==true||!is_string($r['button_url']??null)||$r['button_url']===''
            ||($r['price_link_url']??null)!==$r['button_url']||($plan['platform']??null)!=='telegram'
            ||($plan['publication_id']??null)!==$r['publication_id']||($plan['old_version_id']??null)!==$r['previous_version_id']
            ||($plan['post_url']??null)!==$origin||($plan['message_id']??null)!==(string)$old
            ||($plan['monitor_price']??null)!==$r['monitor_price']||!is_string($plan['text']??null)
            ||($r['text']??null)!==$plan['text']||($r['text_sha256']??null)!==hash('sha256',$plan['text'])
            ||!is_string($plan['photo_signature']??null)||($r['photo_signature']??null)!==$plan['photo_signature']
            ||(array_key_exists('provider_write_attempts',$post)&&$post['provider_write_attempts']!==1))return false;
        if(!$mixed){
            $max=array_values($partial['posts'])[0];
            return count($partial['posts'])===1&&($max['plan']['platform']??null)==='max'
                &&($max['provider_write_attempts']??null)===1&&!array_key_exists('receipt',$max);
        }
        if(!delivery_closed_max_confirmed_telegram($partial))return false;
        foreach($partial['posts'] as $entry)if($entry['plan']['platform']==='telegram'){
            $prior=$entry['receipt'];
            return $prior['publication_id']===$r['publication_id']&&$prior['message_id']===(string)$old
                &&$prior['post_url']===$origin&&($prior['text']??null)===$entry['plan']['text'];
        }
        return false;
    }

    /** Ephemeral evidence from this pass, never a saved Telegram receipt. */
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
            && is_string($h['operation']??null) && ($state['completed'][$tv]['operation']??null)!==$h['operation']
            && ($proof['hold_hash']??null)===tg279Hash($h) && is_int($proof['at']??null) && $proof['at']>0
            && is_string($proof['origin']??null) && monitor_hook_telegram_redirect($tv)===[$proof['origin'],$s['url']]
            && $proof['origin']!==$s['url'] && ($p['tourvisor_hotel_id']??null)===$tv
            && isset($p['price'],$p['record_id'],$p['observed_at'])
            && $p['price']===($price['price']??null) && $p['record_id']===($price['record_id']??null)
            && $p['observed_at']===($price['observed_at']??null) && delivery_distinct_observation($h,$proof['at'],$p)
            && (array_key_exists('copy_binding',$proof)
                ? $readyActive && self::partialMatches($s,$state,$proof,$ready['receipt'])
                : ($h['reason']??null)==='unconfirmed_provider_attempt_unchanged');
    }

    /** Keep an unchanged, recently confirmed caption when selection moves in either
     * direction. Equal observation times still require the existing tie checks.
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
        if($now-$previous<0 || $now-$previous>=86400 || $current===$previous || $current>$now || $now-$current>=129600)return false;
        $local=static fn(int $at):string=>(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i');
        $suffix=static fn(int $at):string=>"\nЦена найдена мониторингом ".$local($at)." МСК. Стоимость и наличие могут измениться.";
        $tail=$suffix($current);
        if(!str_ends_with($next['block'],$tail))return false;
        $old=substr($next['block'],0,-strlen($tail)).$suffix($previous);
        return hash('sha256',$old)===$prior['terms_sha256'];
    }

    /** A newer XML observation can have the same visible terms as BOTH confirmed
     * destinations. This comparison never supplies an edit proof or renews a mark. */
    private static function heldCopyUnchanged(array $s,array $state,array $ads,array $offer,array $next,int $now):bool
    {
        $tv=$s['tv'];$saved=$state['telegram_ads']??[];$receipt=$state['ready_cycle']['receipt']??[];
        $copy=$saved['confirmed'][$tv]??null;$original=$state['telegram_confirmed'][$tv]??null;
        $h=$state['holds'][$tv]??[];
        if(!self::partialTarget($tv)||!defined('PRICE_TG_ADS_ENABLED')||PRICE_TG_ADS_ENABLED!==true
            ||($h['reason']??null)!=='partial_write_or_readback_unavailable'
            ||($state['completed'][$tv]['operation']??null)===($h['operation']??null)
            ||isset($state['pending'])||isset($state['feed_batch'])||isset($state['xml_pending'])
            ||array_key_exists($tv,$state['telegram_withdrawal']??[])
            ||($receipt['kind']??null)!=='ready-generation-v2'||($receipt['admit_until']??0)<=$now
            ||!function_exists('price_ready_pass_matches')||!price_ready_pass_matches($state,$receipt)
            ||($saved['scope']??null)!==self::digest()||!is_array($copy)||!is_array($original)
            ||($ads['confirmed'][$tv]??null)!==$copy)return false;
        foreach(['held','pending','declined','unknown'] as $key)
            if(array_key_exists($tv,$saved[$key]??[])||array_key_exists($tv,$ads[$key]??[]))return false;
        [$old,$mid,$pub]=self::PARTIAL_COPIES[$tv];
        $origin='https://t.me/any_toour/'.$old;$url='https://t.me/anytour/'.$mid;
        return $s['group']==='moved'&&$s['cid']===6&&$s['mid']===$mid&&$s['publication']===$pub&&$s['url']===$url
            &&monitor_hook_transferred_telegram_target($tv)===[$origin,$url,$pub,$mid]
            &&monitor_hook_telegram_redirect($tv)===[$origin,$url]
            &&($copy['platform']??null)==='telegram'&&($copy['publication_id']??null)===$pub
            &&($copy['amount']??null)===$offer['price']&&($original['price']??null)===$offer['price']
            &&($original['record_id']??null)===($copy['record_id']??null)
            &&($original['observed_at']??null)===($copy['observed_at']??null)
            &&self::sameFreshTerms($s,$copy,$next,$now)
            &&tg279Epoch($copy['observed_at'])<tg279Epoch($next['observed_at']);
    }

    /** Retain only destination IDs. The next pass *must* load a new, matched pair of XMLs. */
    public static function reconcile(array $snapshot,array $telegram,array $all,array $ads,array $state,int $now,array $maxOnly=[],array $refusals=[],bool $clockRefresh=false):array
    {
        $items=array_column($snapshot['items'],'tourvisorHotelId');
        $map=self::publicMap();
        tg279Need(count($items)===1589 && count($snapshot['items'])===1589 && self::completeProjection($map,$telegram)
            && $telegram===$all && !array_diff_key($map,array_flip($items)),'telegram_catalogue');
        $scope=self::additional();
        $clocks=$fresh=$held=$pending=$done=$empty=$unchanged=$unread=[];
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
                || isset($state['telegram_pending'][$tv]) || isset($state['telegram_verify'][$tv])){$held[]=$tv;continue;}
            $readOnly=array_key_exists($tv,$state['holds']??[]) && !isset($maxOnly[$tv])
                && (($lookup[$tv]['state']??null)!=='no_fresh_observation' || !self::blankAllowed($s,$state));
            if($readOnly && (!self::partialTarget($tv)||isset($refusals[$tv])||$lookup[$tv]['state']!=='observed')){
                $held[]=$tv;continue;
            }
            $prior=$ads['confirmed'][$tv]??$ads['previous'][$tv]??null;
            try{
                if(($prior['state']??null)==='withdrawn')tg279Need(
                    ($state['ready_cycle']['state']??null)==='started' && self::blankAllowed($s,$state)
                    && ($state['telegram_ads']['confirmed'][$tv]??null)===$prior,'blank_held');
                $o=TelegramPricePreview::checkFeeds($s,$lookup[$tv],$telegram[$tv],$all[$tv],
                    $snapshot['revision'],$snapshot['generatedAt'],$now);
                if(!$o){if(($lookup[$tv]['state']??null)==='unread')$unread[]=$tv;else $empty[]=$tv;continue;}
                tg279PlainRoom($o['roomType']);
                if(array_key_exists($tv,$state['holds']??[])){
                    $price=tg279Price($tv,$o,$snapshot['generatedAt'],$now)+['price'=>$o['price']];
                    if($readOnly){
                        if(self::heldCopyUnchanged($s,$state,$ads,$o,$price,$now))$unchanged[]=$tv;
                        else $held[]=$tv;
                        continue;
                    }
                    tg279Need(self::maxOnlyMatches($s,$state,$maxOnly[$tv],$price),'legacy_copy');
                }
                if(($prior['record_id']??null)===$o['recordId']){
                    tg279Need(($prior['tv']??null)===$tv && ($prior['mid']??null)===$s['mid']
                        && ($prior['state']??null)===($s['cid']===10?'confirmed':'verified')
                        && ($prior['terms_sha256']??null)===hash('sha256',$telegram[$tv]['block']),'telegram_mark');
                    $done[]=$tv;continue;
                }
                if(!isset($refusals[$tv]) && self::sameFreshTerms($s,$ads['confirmed'][$tv]??null,
                    $candidate=tg279Price($tv,$o,$snapshot['generatedAt'],$now),$now)){
                    $then=tg279Epoch($ads['confirmed'][$tv]['observed_at']);
                    if(!$clockRefresh || intdiv(tg279Epoch($candidate['observed_at']),60)<=intdiv($then,60)){
                        $unchanged[]=$tv;continue;
                    }
                    $clocks[$tv]=$then;
                }
                $fresh[$tv]=$lookup[$tv];
            }catch(RuntimeException|TypeError $e){$held[]=$tv;}
        }
        $waiting=array_keys(array_intersect_key(array_flip($old),$fresh)+$fresh);
        tg279Need(count($waiting)+count($pending)+count($held)+count($done)+count($empty)+count($unchanged)+count($unread)===count(array_diff_key($scope,monitor_price_owner_excluded())),'telegram_count');
        return compact('waiting','pending','held','done','empty','fresh','unchanged','unread','clocks');
    }
}
