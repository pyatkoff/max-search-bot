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
    foreach($reply[2]??[] as $version)($c->options[CURLOPT_HEADERFUNCTION])($c,'X-AnyTour-Telegram-Revision: '.$version."\r\n");
    foreach($versions as $version)($c->options[CURLOPT_HEADERFUNCTION])($c,'X-AnyTour-Price-Revision: '.$version."\r\n");
    return ($c->options[CURLOPT_WRITEFUNCTION])($c,$bytes)===strlen($bytes);
}
function curl_getinfo(object $c,int $key):int{return 200;}
function curl_close(object $c):void {}

$combined=($argv[1]??'')==='--telegram';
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
        check($telegram===$GLOBALS['expectTelegram'],'snapshot_scope');
        check($timeoutSeconds>0&&$timeoutSeconds<=12,'snapshot_deadline');
        return $telegram?['revision'=>$GLOBALS['tgStable'],'maxRevision'=>$GLOBALS['stable']]:['revision'=>$GLOBALS['stable']];
    }
    public static function verify(string $original,string $public,string $file,array $snapshot,int $now):bool {
        $telegram=$GLOBALS['combined']&&$file!=='hotel-posts-max.xml';
        check($now===time()&&$snapshot['revision']===$GLOBALS[$telegram?'tgStable':'stable'],'projection_inputs');
        if(!empty($GLOBALS['drift']))file_put_contents('feed/'.$file,$original.'!');
        $expected=str_replace('MAX-template','MAX-live',$original);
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
try{
    check(chdir($root)&&!monitor_price_live_max(),'no_route');
    foreach($files as $i=>$bytes)file_put_contents('feed/'.$names[$i],$bytes);
    $legacy=[$render(0),$render(1),$render(2)];
    check(str_contains($legacy[0],'MAX-old-price')&&str_contains($legacy[1],'MAX-old-price'),'initial_static');
    foreach($fixture as $path=>$data){
        check(!monitor_price_live_max(),'install_before_route');
        file_put_contents($path,$data);
    }
    check(monitor_price_live_max(),'live');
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
    rmdir($root.'/feed');rmdir($root.'/services');rmdir($root);
}
