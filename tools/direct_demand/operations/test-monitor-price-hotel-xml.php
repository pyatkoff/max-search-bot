<?php
declare(strict_types=1);
// Pass the freshly generated CLI bundle as argv[1]. Do not execute it.
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-telegram-ads19.php';
require __DIR__.'/monitor-price-delivery.php';
function hook_need(bool $ok,string $why):void {monitor_price_require($ok,$why);}
hook_need(isset($argv[1]) && preg_match('/^const HOOK_HOTEL_XML_B64="([A-Za-z0-9+\/=]+)";$/m',
    file_get_contents($argv[1]),$m)===1,'bundle_scope_missing');
define('HOOK_HOTEL_XML_B64',$m[1]);
define('HOOK_WRITER_B64',base64_encode('in_memory_only'));
// Load the actual read-only checks, never the production entry point.
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
foreach(['hook_route_index'=>'hook_load_telegram_reader','hook_attempt_photo'=>'hook_attempt_compare',
    'hook_attempt_telegram_caption'=>'hook_attempt_post_readback','hook_context'=>'hook_prepare_feed'] as $from=>$to){
    $start=strpos($driver,'function '.$from.'(');
    eval(substr($driver,$start,strpos($driver,'function '.$to.'(',$start)-$start));
}
function hook_git(...$args):string {return $GLOBALS['pins'];}
function hook_measure(array &$out,string $k,Closure $fn):mixed {return $fn();}
function hook_runtime():string {return 'same';}
function hook_load_telegram_reader():void {}
function hook_append($lock,array $state):void {}
function hook_original_proofs(array $row,bool $telegram):array {
    global $route;
    hook_need($telegram && $row['posts']['telegram']===$route['source_url'],'unexpected_editor_scope');
    return ['telegram'=>['publication_id'=>$route['source_publication_id'],'message_id'=>basename($route['source_url'])]];
}
function hook_journal($operation):?array {return $GLOBALS['journal'];}
class ConversationDb {static function connection(){return null;}}
class ChannelPostRegistryService {function publication($id):?array{return $GLOBALS['db'][$id]??null;}}
class ChannelPostButtonTransport {static function buttonLabel($post):string{return $post['label'];} static function buttonUrl($post):string{return $post['button'];}}
class PromotedHotelPriceWriter {static function publicBytes($url):string{return $GLOBALS['html'][$url];}}
function hook_snapshots(...$args):array{return [$GLOBALS['tv']=>$GLOBALS['snapshot']];}
function hook_read($path,...$args):string{return $GLOBALS['files'][basename($path)];}
function hook_get($url,...$args):string{return hook_read($url);}
function hook_verify_public_feed($url,$hash,$deadline):void{hook_need(hash('sha256',hook_get($url))===$hash,'hash_changed');}
function hook_child($source,$vars):void{
    global $writes,$files,$row,$price;
    hook_need($source==='in_memory_only' && isset($vars['APPROVED_PRICE_XML_RECEIPT']),'unexpected_post_write');
    $input=json_decode(base64_decode($vars['PUBLIC_STATIC_FEED_INPUT_B64']),true,64,JSON_THROW_ON_ERROR);
    hook_need(count($input['files'])===3 && count($input['price_updates'])===1,'unexpected_scope');
    foreach($input['files'] as $file){
        $name=$file['name'];
        $xml=base64_decode($file['content_base64']);
        hook_need(hook_route_index($xml)===hook_route_index($files[$name]),'route_rewritten');
        $doc=new DOMDocument();$doc->loadXML($xml,LIBXML_NONET);
        foreach($doc->getElementsByTagName('offer') as $offer){
            $platform=str_starts_with($offer->getAttribute('id'),'max_')?'max':'telegram';
            hook_need($offer->getElementsByTagName('description')->item(0)->textContent===monitor_hook_draft($row['templates'][$platform],$price)
                && $offer->getElementsByTagName('price')->item(0)->textContent===monitor_price_amount($price['price']),'stale_terms');
        }
        $files[$name]=$xml;
    }
    $writes++;
}
function reject_hotel(Closure $fn):void{
    global $rejected;
    try{$fn();}catch(RuntimeException $e){$rejected++;return;}
    throw new LogicException('unsafe_route_accepted');
}
function widget(string $url,string $text):string{
    return '<div data-post="'.substr($url,13).'"><a class="tgme_widget_message_date" href="'.$url.'">date</a>'
        .'<div class="tgme_widget_message_photo_wrap"></div><div class="tgme_widget_message_text">'
        .str_replace("\n",'<br>',htmlspecialchars($text)).'</div>'
        .'<a class="tgme_widget_message_inline_button" href="https://example.org/hotel">' . (str_contains($url,'/anytour/')?'✈️ Рассчитать на мои даты':'✈️ Узнать стоимость тура') . '</a></div>';
}
$roster=array_column(json_decode(file_get_contents(__DIR__.'/monitor-price-feed55-approved-20261208.json'),true)['rows'],null,'tourvisor_hotel_id');
$original=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0]['source'];
$rejected=$writes=0;
$pins="e1abef13712c71bed708877da9d70fa42ef060b1\nb32c1c3f64fc2154e727a51aaa545cb8862e086a";
hook_need(array_keys(delivery_hotel_xml_scope())===[236,1589,2522,2794,26844,64918,73082],'scope_drift');
foreach(delivery_hotel_xml_scope() as $tv=>$route){
    $row=$roster[$tv];$now=time();$until=$now+500;
    hook_need(monitor_hook_telegram_redirect($tv)===null,'post_editor_expanded');
    $snapshot=$original;
    $snapshot['scope']['tourvisorHotelIds']=[$tv];$snapshot['item']['tourvisorHotelId']=$tv;
    $snapshot['generatedAt']=gmdate('c',$now);
    foreach($snapshot['item']['offers'] as &$offer){
        $offer['tourvisorHotelId']=$tv;$offer['expiresAt']=gmdate('c',$now+600);
    }
    unset($offer);
    $price=monitor_price_observation($snapshot,$tv,$now);
    $draft=monitor_hook_draft($row['templates']['telegram'],$price);
    $db=$html=$files=$blocks=[];
    $src=$route['source_publication_id'];$dst=$route['publication_id'];
    foreach([$src,$dst] as $id){
        $source=$id===$src;
        $version=$source?$route['source_version']+10:$route['version'];
        $url=$source?$route['source_url']:$route['url'];$body=$source?$draft:'Описание отеля';
        $meta=['hotel_catalog_id'=>$tv];
        if($source)$meta['monitor_price_record_id']=$price['record_id'];
        $db[$id]=['project_key'=>'anytour','state'=>'sent','platform'=>'telegram','publication_id'=>$id,'version_id'=>$version,
            'label'=>$source?'✈️ Узнать стоимость тура':'✈️ Рассчитать на мои даты',
            'external_message_id'=>basename($url),'channel_id'=>$source?'-1002262666616':'-1001845835645','button'=>'https://example.org/hotel',
            'snapshot'=>['post_url'=>$url,'text'=>$body,'metadata'=>$meta,'attachments'=>[['type'=>'image','photo_id'=>'photo']]]];
        $html[str_replace('t.me/','t.me/s/',$url)]=widget($url,$body);
    }
    $journal=['complete'=>true,'operation'=>monitor_price_operation($price),'feed_binding'=>$row['feed_binding'],
        'posts'=>[['state'=>'confirmed','receipt'=>['platform'=>'telegram','version_id'=>$db[$src]['version_id'],'publication_id'=>$src,
        'message_id'=>basename($route['source_url']),'post_url'=>$route['source_url'],'existing_message_reused'=>true,
        'body_photo_button_verified'=>true,'text_sha256'=>hash('sha256',$draft),'text'=>$draft]]]];
    foreach(['telegram'=>$route['url'],'max'=>$row['feed_binding']['destinations']['max']] as $platform=>$url){
        $blocks[$platform]='<offer id="'.$row['feed_binding']['offer_ids'][$platform].'"><url>'.htmlspecialchars($url)
            .'</url><price>1</price><description>old</description></offer>';
    }
    foreach(['telegram','max','all'] as $key){
        $files['hotel-posts-'.$key.'.xml']='<yml_catalog date="old"><offers>'.($blocks[$key]??implode('',$blocks)).'</offers></yml_catalog>';
    }
    $feeds=[];hook_route_feeds($feeds,$until);
    $read=static fn($r,$f,$p,$deadline)=>delivery_hotel_xml_binding($r,$f,$p,$deadline);
    $receipt=['collector_run_id'=>'A','receipt_sha256'=>str_repeat('c',64),'deadline'=>$now+900];
    $initial=['nightly_cycle'=>['state'=>'started','collector_run_id'=>'A','native_receipt_sha256'=>$receipt['receipt_sha256']],
        'telegram_confirmed'=>[$tv=>delivery_mark($price)]];
    $run=static function(array &$state,int $permit)use($receipt,$row,$until):array{
        $out=['scanned_pairs'=>0,'held_pairs'=>0,'held_ids'=>[]];
        hook_deliver_channels([$row],new DateTimeImmutable(),['admit_until'=>$until,'pair_limit'=>1],
            $state,null,'same',$receipt,fn()=>$permit,$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
        return $out;
    };
    $before=$writes;$state=$initial;
    if($tv===1589){
        try {
            $read($row,$feeds,$price,$until);
            throw new LogicException('TV1589 must fail before registry read');
        } catch (RuntimeException $error) {
            hook_need($error->getMessage()==='hotel_xml_map_missing','unrelated_refusal');
            $rejected++;
        }
        $out=$run($state,$until);
        hook_need($writes===$before && $out['channel_delivery']['xml']['held'][$tv]==='hotel_xml_map_missing','unmapped_route_accepted');
        continue;
    }
    $wait=[$tv=>$price['record_id']];
    $blocked=$state;$blocked['telegram_pending'][$tv]=['operation'=>'unresolved'];
    hook_need(delivery_hotel_ready($wait,$blocked,99999,[$tv])===[],'pending_claimed');
    $held=$state;$held['holds'][$tv]=['operation'=>'prior'];
    hook_need(delivery_hotel_ready($wait,$held,99999,[$tv])===[],'hold_claimed');
    $changed=$state;$changed['telegram_confirmed'][$tv]['record_id']=str_repeat('f',64);
    hook_need(delivery_hotel_ready($wait,$changed,99999,[$tv])===[],'different_record_claimed');
    hook_need(delivery_hotel_ready($wait,$state,99999,[])===[],'other_hotel_claimed');
    hook_need(delivery_hotel_ready($wait,$state,99999,[$tv,$tv])===[$tv]
        && delivery_hotel_ready($wait,$state,$tv,[$tv])===[],'late_claim_not_once');
    $binding=$read($row,$feeds,$price,$until);
    hook_need($binding['posts']===$row['posts'] && $row===$roster[$tv]
        && $binding['destinations']['telegram']===$route['url'],'native_post_changed');
    $bad=$row;$bad['templates']['max'].=' other';
    reject_hotel(fn()=>$read($bad,$feeds,$price,$until));
    reject_hotel(fn()=>$read($row,$feeds,$price,$now));
    $saved=$pins;$pins='changed';reject_hotel(fn()=>$read($row,$feeds,$price,$until));$pins=$saved;
    foreach($feeds as $side=>$map)foreach($map as $file=>$offers)foreach($offers as $key=>$url){
        $changed=$feeds;$changed[$side][$file][$key]='https://example.org/other';
        reject_hotel(fn()=>$read($row,$changed,$price,$until));
    }
    foreach([$src,$dst] as $id){
        $saved=$db[$id];
        foreach(['state','channel_id','publication_id','external_message_id','version_id','button','label'] as $key){
            $db[$id][$key]='0';
            reject_hotel(fn()=>$read($row,$feeds,$price,$until));$db[$id]=$saved;
        }
        $db[$id]['snapshot']['metadata']['hotel_catalog_id']++;
        reject_hotel(fn()=>$read($row,$feeds,$price,$until));$db[$id]=$saved;
        $url=$saved['snapshot']['post_url'];$path=str_replace('t.me/','t.me/s/',$url);
        $originalHtml=$html[$path];$html[$path]=widget($url,'other');
        reject_hotel(fn()=>$read($row,$feeds,$price,$until));$html[$path]=$originalHtml;
    }
    foreach(['От 99 555 ₽','От 99 555 за двоих','Цена 88888'] as $conflict){
        $db[$dst]['snapshot']['text']=$conflict;
        $html[$path]=widget($route['url'],$conflict);reject_hotel(fn()=>$read($row,$feeds,$price,$until));
    }
    $db[$dst]=$saved;$html[$path]=$originalHtml;
    foreach(['roomType'=>'другой номер','departureDate'=>'2027-04-05','nights'=>7,'mealId'=>3] as $key=>$value){
        $bad=$price;$bad['offer'][$key]=$value;
        reject_hotel(fn()=>$read($row,$feeds,$bad,$until));
    }
    $journal['complete']=false;reject_hotel(fn()=>$read($row,$feeds,$price,$until));$journal['complete']=true;
    foreach(['price'=>$price['price']+1,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($price['observed_at'])-1)] as $key=>$bad){
        $state=$initial;
        $state['telegram_confirmed'][$tv][$key]=$bad;
        $out=$run($state,$until);
        hook_need($writes===$before && !isset($state['xml_pending']) && !isset($state['xml_confirmed'][$tv])
            && ($out['channel_delivery']['xml']['held'][$tv]??null)==='hotel_xml_source_pending','changed_source_accepted');
        $rejected++;
    }
    $state=$initial;unset($state['telegram_confirmed']);$run($state,$until);
    $state=$initial;$run($state,$now-1);
    hook_need($writes===$before && !isset($state['xml_pending']),'write_without_grant');
    $state=$initial;$out=$run($state,$until);$run($state,$until);
    hook_need($writes===$before+1 && isset($state['xml_confirmed'][$tv]) && $out['channel_delivery']['max']['post_writes']===0,
        'missing_or_repeated_xml_'.json_encode($out));
}
hook_need($writes===6,'unexpected_write_count');
echo "Six offline XML updates, TV1589 held, $rejected rejections, no post writes\n";
