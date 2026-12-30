<?php
declare(strict_types=1);
// Offline only. Load the production readback, not the driver's main or a writer.
namespace PriceLiveFeedFixture;
use RuntimeException;
use Throwable;
if(PHP_SAPI!=='cli')exit(1);

function check(bool $ok,string $why):void {
    if(!$ok)throw new RuntimeException($why);
    $GLOBALS['checks']++;
}
function rejects(callable $run,string $why='hook_public_feed_readback_pending'):void {
    try{$run();}catch(RuntimeException $e){check($e->getMessage()===$why,'unexpected_'.$e->getMessage());return;}
    throw new RuntimeException('missed_'.$why);
}
function hook_need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function time():int{return $GLOBALS['clock'];}
function sleep(int $n):int{$GLOBALS['clock']+=$n;return 0;}
function extendedXml(string $body):string {
    return str_replace('</offers>','<offer id="max_19"><url>https://max.ru/test?startapp=tag19</url><description>Additional</description></offer></offers>',$body);
}
function curl_init(string $url):object {
    check(in_array($url,$GLOBALS['urls'],true),'unexpected_url');
    return (object)['url'=>$url,'options'=>[]];
}
function curl_setopt_array(object $c,array $args):bool {
    check($args[CURLOPT_FOLLOWLOCATION]===false&&$args[CURLOPT_SSL_VERIFYPEER]===true
        &&$args[CURLOPT_SSL_VERIFYHOST]===2&&$args[CURLOPT_TIMEOUT]>=1,'transport_policy');
    $c->options=$args;
    return true;
}
function curl_setopt(object $c,int $key,callable $fn):bool {$c->options[$key]=$fn;return true;}
function curl_exec(object $c):bool {
    $GLOBALS['reads'][]=$c->url;
    $reply=array_shift($GLOBALS['replies']);
    check(is_array($reply),'unexpected_read');
    [$bytes,$versions]=$reply;
    foreach($reply[3]??[] as $version)($c->options[CURLOPT_HEADERFUNCTION])($c,'X-AnyTour-Max-Supplement-Revision: '.$version."\r\n");
    foreach($reply[2]??[] as $version)($c->options[CURLOPT_HEADERFUNCTION])($c,'X-AnyTour-Telegram-Revision: '.$version."\r\n");
    foreach($versions as $version)($c->options[CURLOPT_HEADERFUNCTION])($c,'X-AnyTour-Price-Revision: '.$version."\r\n");
    return ($c->options[CURLOPT_WRITEFUNCTION])($c,$bytes)===strlen($bytes);
}
function curl_getinfo(object $c,int $key):int{return 200;}
function curl_close(object $c):void {}

$release=$argv[1]??'';
$owner5=in_array($release,['--owner5-off','--owner5-on'],true);
$priced=$owner5||in_array($release,['--priced-off','--priced-on'],true);
$extension=$priced||in_array($release,['--max170-off','--max170-on'],true);
$active=in_array($release,['--max170-on','--priced-on','--owner5-on'],true);
$modern=$extension||$release==='--current';
$combined=$modern||$release==='--telegram';
$checks=0;$clock=1800000000;
// Eight historical TG offer IDs are publication aliases. The new renderer
// suppresses their prices. They must never become post editor targets.
$roster=json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),true,64,JSON_THROW_ON_ERROR)['rows'];
$extra=json_decode(file_get_contents(__DIR__.'/monitor-price-feed55-approved-20261208.json'),true,64,JSON_THROW_ON_ERROR)['rows'];
$editorIds=array_column(array_merge($roster,$extra),'tourvisor_hotel_id');
check(count($editorIds)===1043&&!array_intersect([228,516,877,1554,1654,2077,3726,3737],$editorIds),'telegram_alias_in_editor');
$root=sys_get_temp_dir().'/price-live-'.bin2hex(random_bytes(12));
check(mkdir($root,0700)&&mkdir($root.'/feed')&&mkdir($root.'/services'),'private_fixture');
$cwd=getcwd();
$fixture=[
    'services/HotelOfferFeed.php'=><<<'READER'
<?php
namespace PriceLiveFeedFixture;
final class HotelOfferFeed {
    public static function snapshot(?int $timeoutSeconds=null,bool $telegram=false):array {
        check(($GLOBALS['bulk']??false)||$telegram===$GLOBALS['expectTelegram'],'snapshot_scope');
        check($timeoutSeconds>0&&$timeoutSeconds<=12,'snapshot_deadline');
        return $telegram?['revision'=>$GLOBALS['tgStable'],'maxRevision'=>$GLOBALS['stable']]+($GLOBALS['catalogue']??[]):['revision'=>$GLOBALS['stable']];
    }
    public static function verify(string $original,string $public,string $file,array $snapshot,int $now):bool {
        $telegram=$GLOBALS['combined']&&$file!=='hotel-posts-max.xml';
        check($now===time()&&$snapshot['revision']===$GLOBALS[($telegram||$GLOBALS['active'])?'tgStable':'stable'],'projection_inputs');
        if($GLOBALS['priced']){
            $route=self::routeXml($original,$file,$snapshot,$now);
            return $public===preg_replace_callback('~<offer .*?</offer>~s',
                static fn($match)=>str_contains($match[0],'<price>')?$match[0]:'',$route);
        }
        if(!empty($GLOBALS['drift']))file_put_contents('feed/'.$file,$original.'!');
        $expected=str_replace('MAX-template','MAX-live',$original);
        if($GLOBALS['active']&&$file!=='hotel-posts-telegram.xml')$expected=extendedXml($expected);
        return $public===($telegram?str_replace('TG-template','TG-live',$expected):$expected);
    }
}
READER,
    'feed/hotel-offers.php'=>"<?php /* offline endpoint */\n",
    'feed/.htaccess'=>"# offline rewrite\n"
];
$other=[];
foreach($fixture as $path=>$data){
    $other[$path]=$data."\n";
    if($combined)[$fixture[$path],$other[$path]]=[$other[$path],$data];
}
$contract=file_get_contents(__DIR__.'/monitor-price-contract.php');
foreach($fixture as $path=>$data){
    $digests=array_map(fn($f)=>hash('sha256',$f[$path]),$combined?[$other,$fixture]:[$fixture,$other]);
    $contract=preg_replace_callback("~'".preg_quote($path,'~')."'=>'[a-f0-9]{64}'~",
        static function()use(&$digests,$path){return "'".$path."'=>'".array_shift($digests)."'";},$contract,-1,$n);
    check($n===2&&$digests===[],'new_pin_required');
}
$readyReader=($combined?$fixture['services/HotelOfferFeed.php']:$other['services/HotelOfferFeed.php']).'/* READY source */';
$contract=str_replace('bdc15a61aa9a7cab050daec3634e15cd29680d23e932b04bf3e54d0b653bfb91',hash('sha256',$readyReader),$contract);
$readyRenderer=$readyReader;
$excludedRenderer=$fixture['services/HotelOfferFeed.php']."\n/* excluded */\n";
$contract=str_replace('f598f1066b7665e38b9aceae0a12b947035e0db3da45490d6d07969d18ac266e',hash('sha256',$excludedRenderer),$contract);
// The three current release cases run in separate CLI processes. Only
// substitute exact file hashes in this private, network-free fixture.
if($modern){
    $reader='services/HotelOfferFeed.php';
    $current=str_replace('final class HotelOfferFeed {', "final class HotelOfferFeed {\n    public const TELEGRAM_ORIGINALS=[];", $fixture[$reader]);
    $next=str_replace('public const TELEGRAM_ORIGINALS=[];', <<<'METHODS'
public const TELEGRAM_ORIGINALS=[];
    public static function expandedEnabled():bool{return $GLOBALS['active'];}
    public static function max190Revision(array $snapshot):string{
        check($snapshot['revision']===$GLOBALS['tgStable'],'expanded_snapshot');
        return $GLOBALS['supplementStable'];
    }
METHODS,$current);
    $only=str_replace('public const TELEGRAM_ORIGINALS=[];', <<<'METHODS'
public const TELEGRAM_ORIGINALS=[];
    public static function routeXml(string $xml,string $file,array $snapshot,int $now):string{
        check($now===time(),'projection_time');
        $xml=str_replace(['MAX-template','TG-template'],['MAX-live','TG-live'],$xml);
        $price=($GLOBALS['split']??'')===$file?13:12;
        if(empty($GLOBALS['blank']))$xml=str_replace('</url>','</url><price>'.$price.'</price>',$xml);
        return $GLOBALS['active']&&$file!=='hotel-posts-telegram.xml'?extendedXml($xml):$xml;
    }
METHODS,$next);
    $endpoint="<?php /* exact MAX170 entry point */\n";
    $helper="<?php /* exact supplement reader */\n";
    $catalogueFile='{"rows":[17]}';
    $archived=$only."\n/* five owner exclusions */\n";
    $pins=[
        'b9191adb5d60e8f1101885e19234859d29becd1522f9f2400aebfcec7452ea7e'=>$archived,
        'd81aea39f8eb4aeb84c2b437ddaab97197a6df39377dc51a40bfee829884736a'=>$current,
        '9fe2e3c78f00e9d4563d270e890917f3efaecec9aab078e326b3bc1c974d1486'=>$next,
        '1819a79c1a55e8bf9e21813044d6ecdd2b578268cb241cd7686cf9b0aa1a9123'=>$only,
        '1693bf87a029e6e6ef2cd72c5db7b7bf74ea6599d3d5e05a9252bd0104a3aba6'=>$endpoint,
        '1cbaa2ee89a27200742fde9957172b86ee594f9f211305fe3ec0ac44d23f4171'=>$helper,
        'f51fbfc3fd31cbd488498927b65a49e9fcfae09e4886863b134553097b351827'=>$catalogueFile,
    ];
    foreach($pins as $digest=>$raw){
        check(substr_count($contract,$digest)===1,'unexpected_pin');
        $contract=str_replace($digest,hash('sha256',$raw),$contract);
    }
    $fixture[$reader]=$current;
    $originalEndpoint=$fixture['feed/hotel-offers.php'];
    $extraPaths=['services/Max190FeedSupplement.php'=>$helper,'resources/max190-feed-supplement.json'=>$catalogueFile];
    if($extension){
        $fixture[$reader]=$owner5?$archived:($priced?$only:$next);
        $fixture['feed/hotel-offers.php']=$endpoint;
        $fixture=['services/Max190FeedSupplement.php'=>$helper,'resources/max190-feed-supplement.json'=>$catalogueFile]+$fixture;
    }
    check(mkdir($root.'/resources'),'resources');
}
$source=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$start=strpos($source,'function hook_read(');
$end=strpos($source,'function hook_journal(');
$transport=strpos($source,'function hook_get(');
$stop=strpos($source,'/** Read the same retained minima');
check($start<$end&&$end<$transport&&$transport<$stop,'sections');
eval('namespace '.__NAMESPACE__.'; use DateTimeImmutable; use DateTimeZone; use DOMDocument; use RuntimeException; use Throwable; '
    .substr($contract,strpos($contract,'/**')).substr($source,$start,$end-$start).substr($source,$transport,$stop-$transport));
$names=['hotel-posts-max.xml','hotel-posts-all.xml','hotel-posts-telegram.xml'];
$urls=array_map(fn($name)=>'https://app.anytoour.ru/feed/'.$name,$names);
$xml='<yml_catalog date="2026-12-21 20:30"><shop><offers>';
$max='<offer id="max_17"><url>https://max.ru/test?startapp=tag</url><description>MAX-template</description></offer>';
$tg='<offer id="tg_17"><url>https://t.me/test/1</url><description>TG-template</description></offer>';
$end='</offers></shop></yml_catalog>';
$files=[$xml.$max.$end,$xml.$max.$tg.$end,$xml.$tg.$end];
$update=['price'=>['price'=>10000],'descriptions'=>['telegram'=>'TG-new','max'=>'MAX-old-price'],
    'binding'=>['offer_ids'=>['max'=>'max_17','telegram'=>'tg_17'],
        'destinations'=>['max'=>'https://max.ru/test?startapp=tag','telegram'=>'https://t.me/test/1']]];
$render=fn(int $id)=>monitor_price_render_feed($files[$id],[$update],$names[$id],time());
$verify=fn(int $id,int $seconds=30)=>hook_verify_public_feed($urls[$id],hash('sha256',$files[$id]),time()+$seconds);
$stable=str_repeat('a',64);
$tgStable=str_repeat('c',64);
$stale=str_repeat('b',64);
$gateStart=strpos($source,'function hook_ready_renderer_gate(');
$gateEnd=strpos($source,'/** Separate CLI lane.', $gateStart);
check($gateStart!==false&&$gateEnd>$gateStart,'ready_gate_section');
eval('namespace '.__NAMESPACE__.'; '.substr($source,$gateStart,$gateEnd-$gateStart));
try{
    check(chdir($root)&&!monitor_price_live_max(),'no_route');
    hook_ready_renderer_gate(true); // verifier is independent even if no feed route exists
    rejects(fn()=>hook_ready_renderer_gate(false),'hook_ready_public_renderer_required');
    foreach($files as $i=>$bytes)file_put_contents('feed/'.$names[$i],$bytes);
    $legacy=[$render(0),$render(1),$render(2)];
    check(str_contains($legacy[0],'MAX-old-price')&&str_contains($legacy[1],'MAX-old-price'),'initial_static');
    foreach($fixture as $path=>$data){
        check(!monitor_price_live_max(),'install_before_route');
        file_put_contents($path,$data);
    }
    check(monitor_price_live_max(),'live');
    if($modern){
        check(monitor_price_live_mode(true)==='both' && PRICE_MAX170_ACTIVE===$active
            && defined('PRICE_TG_EXCLUSION5')===$owner5,'exact_tuple');
        if($priced){
            file_put_contents($reader,$owner5?$only:$archived);
            rejects(fn()=>monitor_price_live_mode(true));
            file_put_contents($reader,$fixture[$reader]);
        }
        hook_ready_renderer_gate(false);
        foreach($fixture as $path=>$bytes){
            file_put_contents($path,$bytes.'!');
            rejects(fn()=>hook_ready_renderer_gate(false));
            file_put_contents($path,$bytes);
        }
        foreach($extraPaths as $path=>$bytes){
            if($extension)unlink($path);
            else file_put_contents($path,$bytes);
            rejects(fn()=>monitor_price_live_mode(true));
            if($extension){
                file_put_contents($path.'.else',$bytes);
                symlink(basename($path).'.else',$path);
                rejects(fn()=>monitor_price_live_mode(true));unlink($path.'.else');
            }
            unlink($path);
            if($extension)file_put_contents($path,$bytes);
        }
        file_put_contents('feed/hotel-offers.php',$extension?$originalEndpoint:$endpoint);
        rejects(fn()=>monitor_price_live_mode(true));
        file_put_contents('feed/hotel-offers.php',$fixture['feed/hotel-offers.php']);
        if($extension){
            $active=!$active;
            rejects(fn()=>monitor_price_live_mode(true));
            $active=!$active;
        }
        $supplementStable=str_repeat('e',64);
        $catalogue=['generatedAt'=>gmdate('c',time()),'items'=>[]];
        $good=[];
        foreach($names as $i=>$name){
            $expectTelegram=$i!==0||$active;
            $bytes=str_replace(['MAX-template','TG-template'],['MAX-live','TG-live'],$files[$i]);
            $supp=$i!==2&&$active;
            $body=$priced?str_replace('</url>','</url><price>12</price>',$bytes):($supp?extendedXml($bytes):$bytes);
            $good[$i]=[$body,$i===2?[]:[$stable],$i===0?[]:[$tgStable],$supp?[$supplementStable]:[]];
            $reads=[];$replies=[$good[$i]];$verify($i);
            check($reads===[$urls[$i]],'scope');
            $invalid=$supp?[[],['invalid'],[$supplementStable,$supplementStable]]:[[$supplementStable]];
            foreach($invalid as $header){
                $bad=$good[$i];$bad[3]=$header;
                $reads=[];$replies=[$bad];rejects(fn()=>$verify($i));check(count($reads)===1,'wrong_supplement');
            }
            if($supp){
                $bad=$good[$i];$bad[3]=[$stale];
                $reads=[];$replies=[$bad,$good[$i]];$verify($i);check(count($reads)===2,'retry_supplement');
                $bad=$good[$i];$bad[0]=$bytes;
                $reads=[];$replies=[$bad];rejects(fn()=>$verify($i));
            }
        }
        $delivery=file_get_contents(__DIR__.'/monitor-price-delivery.php');
        foreach(['hook_route_index','hook_route_feeds','hook_route_check','delivery_live_catalogue']as $fn){
            $unit=str_starts_with($fn,'hook_')?$source:$delivery;
            $begin=strpos($unit,'function '.$fn.'(');$last=strpos($unit,"\n}",$begin);
            eval('namespace '.__NAMESPACE__.'; use DOMDocument; use RuntimeException; '.substr($unit,$begin,$last-$begin+2));
        }
        $bulk=true;$reads=[];$replies=[$good[2],$good[0],$good[1]];
        $feeds=$evidence=$out=[];
        hook_route_feeds($feeds,time()+60,$evidence);
        $run=static function($proof)use(&$out){return delivery_live_catalogue($proof,['receipt_sha256'=>str_repeat('f',64)],$out,time()+60);};
        check($run($evidence)===[]&&count($reads)===3,'catalogue');
        $batch=$out['channel_delivery']['xml']['batches'][0];
        check(($batch['max_supplement_revision']??null)===($active?$supplementStable:null),'receipt_revision');
        foreach($names as $name){
            $bad=$evidence;$bad[$name]['supplement']=$stale;
            rejects(fn()=>$run($bad));
        }
        check(count($out['channel_delivery']['xml']['batches'])===1,'invalid_receipt');
        if($priced){
            foreach($names as $i=>$name){
                check($evidence[$name]['public']===hash('sha256',$good[$i][0]),'receipt_is_public_only');
            }
            check(isset($feeds['routes'][$names[1]]['max_19'])===$active
                && !isset($feeds['public'][$names[1]]['max_19']),'supplement_blank_not_advertised');
            // All prices withdrawn: the two original edit routes must still exist.
            $blank=true;
            $empty=$good;
            foreach($empty as &$reply)$reply[0]=$xml.$end;
            unset($reply);
            $cache=[];$replies=[$empty[2],$empty[0],$empty[1]];
            hook_route_feeds($cache,time()+60,$proof);
            check($cache['public'][$names[1]]===[]&&$cache['routes']===$feeds['routes'],'withdrawal_routes');
            $begin=strpos($source,'function hook_route_row(');$last=strpos($source,"\n}",$begin);
            eval('namespace '.__NAMESPACE__.'; '.substr($source,$begin,$last-$begin+2));
            function monitor_hook_transferred_telegram_target(int $id):?array{return null;}
            function monitor_hook_telegram_redirect(int $id):?array{return null;}
            $posts=['telegram'=>'https://t.me/test/1','max'=>'https://max.ru/test'];
            $row=['tourvisor_hotel_id'=>17,'posts'=>$posts,'feed_binding'=>$update['binding']+[
                'tourvisor_hotel_id'=>17,'posts'=>$posts]];
            check(hook_route_row($row,$cache,static fn()=>throw new RuntimeException('provider'))===$row,'preserve_edit_routes');
            // A stale amount in one channel or a public unpriced block must be refused.
            $replies=[$good[2]];rejects(fn()=>$verify(2));
            $replies=[[$files[2],[],[$tgStable]]];rejects(fn()=>$verify(2));
            $blank=false;
            $replies=[$empty[2]];rejects(fn()=>$verify(2));
            $split=$names[1];
            $moved=$good[1];$moved[0]=str_replace('<price>12','<price>13',$moved[0]);
            $replies=[$good[2],$good[0],$moved];
            $cache=[];
            rejects(static function()use(&$cache){hook_route_feeds($cache,time()+60);},'hook_route_feed_unavailable_stop');
            check($cache===[],'no_split_cache');
            $split=null;$replies=[$good[2],$good[0],$good[1]];
            check(hook_route_feeds($cache,time()+60)===$feeds,'restore_same_routes');
            file_put_contents($reader,$next);
            rejects(fn()=>monitor_price_live_mode(true));
            file_put_contents($reader,$only);
        }
        echo "LIVE_FEED_RELEASE_OK release=$release checks=$checks network=0 posts=0\n";
        return;
    }
    if($combined){file_put_contents('services/HotelOfferFeed.php',$readyReader);check(monitor_price_live_mode()==='both','exact_ready_live');file_put_contents('services/HotelOfferFeed.php',$readyReader.'!');rejects(fn()=>monitor_price_live_mode());file_put_contents('services/HotelOfferFeed.php',$fixture['services/HotelOfferFeed.php']);}
    check($render(0)===$files[0]&&$render(2)===$legacy[2],'max_frozen_telegram_identical');
    check(str_contains($render(1),$max)&&str_contains($render(1),'TG-new')&&!str_contains($render(1),'MAX-old-price'),'all_preserves_max');
    rejects(fn()=>monitor_price_render_feed(str_replace('startapp=tag','startapp=bad',$files[1]),[$update],$names[1],time()),
        'monitor_feed_destination_changed');
    foreach($combined?[0,1,2]:[0,1] as $i){
        $expectTelegram=$combined&&$i!==0;
        $live=str_replace('MAX-template','MAX-live',$files[$i]);
        if($expectTelegram)$live=str_replace('TG-template','TG-live',$live);
        $priceHeaders=$i===2?[]:[$stable];
        $telegramHeaders=$expectTelegram?[$tgStable]:[];
        $good=[$live,$priceHeaders,$telegramHeaders];
        $crossed=$expectTelegram?[$live,$priceHeaders,[$stale]]:[$live,[$stale]];
        if($combined&&$i===1){
            $reads=[];$replies=[[$live,[$stale],[$tgStable]],$good];
            $verify($i);
            check(count($reads)===2,'also_check_max_revision');
        }
        $reads=[];$replies=[$crossed,$good];
        $verify($i);
        check($reads===[$urls[$i],$urls[$i]],'read_only_retry');
        $reads=[];$replies=array_fill(0,4,$crossed);
        rejects(fn()=>$verify($i));
        check(count($reads)===3,'retry_limit');
        $reads=[];$replies=[$crossed,$good];
        rejects(fn()=>$verify($i,2));
        check(count($reads)===1,'cutoff');
        $invalid=[
            [$files[$i],$priceHeaders,$telegramHeaders],[$live,[]],[$live,[$stable,$stable],$telegramHeaders],
            [$live,['invalid'],$telegramHeaders],[$live.'!',$priceHeaders,$telegramHeaders],
            [$live,$priceHeaders,[$tgStable,$tgStable]],[$live,$priceHeaders,['invalid']],
            [$live,$priceHeaders,$expectTelegram?[]:[$tgStable]],
        ];
        if($combined&&$i===1){
            $invalid[]=[$live,[],[$tgStable]];
            $invalid[]=[str_replace('TG-live','TG-template',$live),[$stable],[$tgStable]];
        }
        if($i===2)$invalid[]=[$live,[$stable],[$tgStable]];
        foreach($invalid as $wrong){
            $reads=[];$replies=[$wrong,$good];
            rejects(fn()=>$verify($i));
            check(count($reads)===1,'invalid_projection_accepted_or_retried');
        }
        $reads=[];$replies=[$good];$drift=true;
        rejects(fn()=>$verify($i));
        $drift=false;
        $reads=[];rejects(fn()=>$verify($i));
        check($reads===[],'physical_drift_before_read');
        file_put_contents('feed/'.$names[$i],$files[$i]);
    }
    if($combined){
        // Use the real three-file transport, route index and receipt path.
        // No child, publisher or post editor is defined in this process.
        $delivery=file_get_contents(__DIR__.'/monitor-price-delivery.php');
        foreach(['hook_route_index','hook_route_feeds','delivery_held','delivery_live_catalogue','delivery_live_match'] as $fn){
            $unit=str_starts_with($fn,'hook_')?$source:$delivery;
            $begin=strpos($unit,'function '.$fn.'(');
            $last=strpos($unit,"\n}",$begin);
            eval('namespace '.__NAMESPACE__.'; use DOMDocument; use RuntimeException; '.substr($unit,$begin,$last-$begin+2));
        }
        function delivery_hotel_xml_scope():array{return $GLOBALS['hotel'];}
        function hook_route_row(array $row,array $view,callable $publication):array{
            check($view['public']['hotel-posts-all.xml']['tg_17']==='https://t.me/test/1','route_read');
            return $row;
        }
        $hotel=[];$bulk=true;
        $offer=['recordId'=>str_repeat('d',64),'price'=>90210,'ageSecondsAtExport'=>90,'expiresAt'=>gmdate('c',time()+600),
            'tourvisorHotelId'=>17,'departureDate'=>'2027-04-03','departureId'=>1,'adults'=>2,'childrenCount'=>0,
            'currency'=>'RUB','tourId'=>'abc','nights'=>7,'mealId'=>5,'roomType'=>'sea','observedAtRaw'=>'2026-12-22 12:00:00'];
        $catalogue=['generatedAt'=>gmdate('c',time()),'items'=>[['tourvisorHotelId'=>17,'offers'=>[$offer]]]];
        $reads=[];$replies=[];
        foreach([2,0,1] as $i)$replies[]=[str_replace(['MAX-template','TG-template'],['MAX-live','TG-live'],$files[$i]),
            $i===2?[]:[$stable],$i===0?[]:[$tgStable]];
        $feeds=$evidence=$out=[];
        hook_route_feeds($feeds,time()+60,$evidence);
        check(count($reads)===3&&count($evidence)===3,'one_pass');
        $receipt=['receipt_sha256'=>str_repeat('f',64)];
        $run=static function(array $proof)use(&$out,$receipt){return delivery_live_catalogue($proof,$receipt,$out,time()+60);};
        $offers=$run($evidence);
        $price=['tourvisor_hotel_id'=>17,'price'=>$offer['price'],'record_id'=>$offer['recordId'],'offer'=>$offer,
            'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-90)];
        $match=static function(array $price,array $state=[])use(&$out,$offers,$feeds){
            delivery_live_match(17,['tourvisor_hotel_id'=>17],$price,$offers,$feeds,$state,$out,time()+60);
        };
        $match($price);
        foreach(['departureDate','roomType','nights','mealId','observedAtRaw'] as $field){
            $change=$price;$change['offer'][$field]='wrong';
            rejects(fn()=>$match($change),'xml_record_changed');
        }
        foreach(['observed_at','price','record_id'] as $field){
            $change=$price;$change[$field]='wrong';
            rejects(fn()=>$match($change),'xml_record_changed');
        }
        foreach($names as $i=>$name){
            $bad=$evidence;$bad[$name][$i===2?'telegram':'max']=$stale;
            rejects(fn()=>$run($bad));
            $bad=$evidence;unset($bad[$name]);rejects(fn()=>$run($bad));
            $bad=$evidence;$bad[$name]['template']=$stale;rejects(fn()=>$run($bad));
            check(file_get_contents('feed/'.$name)===$files[$i],'no_template_write');
        }
        $hotel=[17=>['blocked'=>true]];
        rejects(fn()=>$match($price),'hotel_xml_map_missing');
        $hotel[17]['blocked']=false;
        rejects(fn()=>$match($price),'hotel_xml_source_pending');
        $pending=['telegram_pending'=>[17=>['operation'=>'unknown']],'telegram_confirmed'=>[17=>$price]];
        rejects(fn()=>$match($price,$pending),'hotel_xml_source_pending');
        check(count($reads)===3&&count($out['channel_delivery']['xml']['batches'])===1
            &&$out['channel_delivery']['xml']['confirmed']===[17],'unexpected_read_or_confirmation');
        $bulk=false;
    }
    if(!$combined){
        $replies=[[$files[2],[]]];$verify(2);
        $replies=[[$files[2].'!',[]]];rejects(fn()=>$verify(2));
    }
    foreach($fixture as $path=>$data){
        file_put_contents($path,$other[$path]);
        rejects(fn()=>$render(0));
        file_put_contents($path,$data.'!');
        rejects(fn()=>$render(0));
        file_put_contents($path,$data);
    }
    if($combined){
        rejects(fn()=>hook_ready_renderer_gate(false),'hook_ready_public_renderer_required'); // old non-READY renderer
        $path='services/HotelOfferFeed.php';
        foreach([$readyRenderer,$excludedRenderer] as $supported){
            file_put_contents($path,$supported);
            hook_ready_renderer_gate(false);check(monitor_price_live_mode(true)==='both','ready_release_accepted');
        }
        file_put_contents($path,$excludedRenderer.'!');
        rejects(fn()=>hook_ready_renderer_gate(false));
        hook_ready_renderer_gate(true); // independent exact Telegram prior verification remains available
        file_put_contents($path,$fixture[$path]);
    }
    unlink('feed/.htaccess');
    check(!monitor_price_live_max()&&[$render(0),$render(1),$render(2)]===$legacy,'rollback');
    $replies=[[$files[0],[]]];$verify(0);
    $replies=[['dynamic',[]]];rejects(fn()=>$verify(0));
    echo "LIVE_FEED_OK checks=$checks network=0 posts=0\n";
}finally{
    chdir($cwd);
    foreach([...array_keys($fixture),...array_map(fn($n)=>'feed/'.$n,$names)] as $path){
        if(is_file($root.'/'.$path))unlink($root.'/'.$path);
    }
    if($modern)rmdir($root.'/resources');
    rmdir($root.'/feed');rmdir($root.'/services');rmdir($root);
}
