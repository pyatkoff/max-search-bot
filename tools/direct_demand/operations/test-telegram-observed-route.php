<?php
declare(strict_types=1);
// No database, network, application bootstrap or writers. Pin one synthetic
// editorial caption, preserving the existing TV, publication and message IDs.
umask(0077);
$folder=sys_get_temp_dir().'/observed-route-'.bin2hex(random_bytes(6));
mkdir($folder,0700);
register_shutdown_function(static function()use($folder){
    foreach(glob($folder.'/*') as $file)unlink($file);
    rmdir($folder);
});
$catalogue=file_get_contents(__DIR__.'/telegram-218.json');
$items=json_decode($catalogue,true,6,JSON_THROW_ON_ERROR);
$tv=111;
$base='Synthetic hotel';
foreach($items as &$item)if($item[0]===$tv)$item[4]=$item[7]=hash('sha256',$base);
unset($item);
$fixture=json_encode($items,JSON_THROW_ON_ERROR);
file_put_contents($folder.'/telegram-218.json',$fixture);
foreach(['telegram-copy.php','telegram-anytour.php','telegram-roster.php','telegram-538.json',
    'telegram-fastfill.php','telegram-price-preview.php','telegram-price-history.php',
    'telegram-delivery-routes.php','telegram-1589-routes.json','telegram-delivery-journal.php'] as $name){
    $data=file_get_contents(__DIR__.'/'.$name);
    if($name==='telegram-copy.php')$data=str_replace(hash('sha256',$catalogue),hash('sha256',$fixture),$data);
    file_put_contents($folder.'/'.$name,$data);
}
// Use one actual contract identity for both the staged route and original delivery code.
symlink(__DIR__.'/monitor-price-contract.php',$folder.'/monitor-price-contract.php');
foreach(['monitor-price-journal-delta-codec.php','monitor-price-journal-delta-tail.php'] as $name)
    symlink(__DIR__.'/'.$name,$folder.'/'.$name);
require_once $folder.'/telegram-delivery-journal.php';
require_once $folder.'/telegram-delivery-routes.php';
require_once __DIR__.'/monitor-price-contract.php';
require_once __DIR__.'/monitor-price-telegram-ads19.php';
require_once __DIR__.'/monitor-price-delivery.php';
function hook_need(bool $yes,string $why):void{monitor_price_require($yes,$why);}
function hook_route_feeds(array &$feeds,?int $cutoff):array{return $feeds;}
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
foreach(['final class HookRouteMismatch','function hook_route_check(','function hook_route_row('] as $entry){
    $ix=strpos($driver,$entry);
    eval(substr($driver,$ix,strpos($driver,"\n}",$ix)-$ix+2));
}
final class ConversationDb {public static function connection():int{return 0;}}
final class ChannelPostRegistryService {
    public function publication(int $id):array{
        hook_need($id===$GLOBALS['s']['publication'],'fixture publication');
        return $GLOBALS['post'];
    }
}
final class TelegramDeliveryStore {
    public static function records(int $db,array $scope):array{
        $s=$GLOBALS['s'];
        hook_need($scope===[$s['tv']=>$s],'fixture scope');
        return [$s['tv']=>[$GLOBALS['raw']]];
    }
}
$s=TelegramCopyRoster::all()[$tv];
[$old,$url,$pub,$mid]=monitor_hook_transferred_telegram_target($tv);
$event=hash('sha256','observed event');
$caption=$base."\n\n💰 Test";
$meta=['capability'=>'supported','source_event_id'=>$event,'source_sequence'=>'1001',
    'source_sequence_scope'=>'telegram_update_id','source_revision_ms'=>'1700000000000'];
$snapshot=['text'=>$caption,'post_url'=>$url,'raw_body'=>['edit_date'=>1700000000],'metadata'=>$meta];
$webhook=['event_id'=>$event,'verified'=>true];
$post=['publication_id'=>$pub,'external_message_id'=>(string)$mid,'platform'=>'telegram','state'=>'sent',
    'source_id'=>2,'source_key'=>'test','start_payload'=>'test','channel_id'=>'-1001845835645',
    'project_key'=>'anytour','version_id'=>15,'snapshot'=>$snapshot,'receipt'=>$webhook];
$raw=['snapshot_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'receipt_json'=>json_encode($webhook,JSON_THROW_ON_ERROR),
    'channel_active'=>1,'source_active'=>1,'post_channel_id'=>6,'busy'=>'0']+$post;
$r=['tv'=>$tv,'mid'=>$mid,'publication_id'=>$pub,'state'=>'verified','platform'=>'telegram','url'=>$url,
    'new_version'=>15,'version'=>14,'binding_sha256'=>hash('sha256','binding'),'at'=>1700000000000,
    'observed_event'=>$event,'observed_snapshot'=>tg259Hash([$raw['snapshot_json'],$raw['receipt_json']]),
    'source_hash'=>hash('sha256','source'),'plan_hash'=>hash('sha256','plan'),'record_id'=>hash('sha256','record'),
    'observed_at'=>'2023-11-14T20:30:00Z','next_hash'=>hash('sha256',$caption),'terms_sha256'=>hash('sha256','💰 Test')];
$ads=['scope'=>TelegramDeliveryRoutes::digest(),'confirmed'=>[$tv=>$r],'pending'=>[],'held'=>[]];
$posts=['telegram'=>$old,'max'=>'https://max.ru/test'];
$row=['tourvisor_hotel_id'=>$tv,'posts'=>$posts,'feed_binding'=>['tourvisor_hotel_id'=>$tv,'posts'=>$posts,
    'offer_ids'=>['telegram'=>'tg_'.$tv,'max'=>'max_'.$tv],'destinations'=>$posts]];
$routes=['tg_'.$tv=>$url,'max_'.$tv=>$posts['max']];
$indexes=['hotel-posts-all.xml'=>$routes,'hotel-posts-telegram.xml'=>$routes,'hotel-posts-max.xml'=>$routes];
$feeds=['local'=>$indexes,'public'=>$indexes];
$checks=0;
$test=static function(array $proof,bool $allow=false)use($tv,$row,$feeds,$url,&$checks){
    $read=delivery_route_reader(time()+60,$feeds,$proof);
    try{$x=$read($row);}
    catch(RuntimeException $e){
        if($allow || $e->getMessage()!=='hook_transferred_telegram_publication_changed')throw $e;
        ++$checks;
        return;
    }
    hook_need($allow && $x['posts']===$row['posts'] && $x['feed_binding']['destinations']['telegram']===$url,'unexpected route');
    ++$checks;
};
$before=serialize([$post,$raw,$ads]);
$test([]);
$test($ads,true);
hook_need($before===serialize([$post,$raw,$ads]),'mutated');
foreach(['held','pending'] as $key)$test([$key=>[$tv=>[]]]+$ads);
$test(['scope'=>'']+$ads);
foreach(['tv'=>112,'mid'=>2,'publication_id'=>1,'new_version'=>16,'next_hash'=>'','terms_sha256'=>'',
    'record_id'=>'','observed_event'=>'','observed_snapshot'=>'','url'=>$old] as $key=>$v)
    $test(['confirmed'=>[$tv=>[$key=>$v]+$r]]+$ads);
foreach(['busy'=>1,'channel_active'=>0,'source_active'=>0,'receipt_json'=>'{}','version_id'=>14,
    'snapshot_json'=>'{}','start_payload'=>'x','source_key'=>'x','state'=>'unknown'] as $k=>$v){
    $save=$raw[$k];$raw[$k]=$v;$test($ads);$raw[$k]=$save;
}
foreach([null,0,999] as $id){$post['snapshot']['metadata']['hotel_catalog_id']=$id;$test($ads);}
$post['snapshot']['metadata']['hotel_catalog_id']=$tv;
$test([],true);
echo "Observed route fixtures passed ($checks)\n";

// Independently exercise every original across both frozen templates and
// public projections. Never inspect a copy registry to authorize an original.
$originals=[132=>[1793,78],236=>[1074,1110],240=>[501,22],358=>[328,65],393=>[1083,85],497=>[1057,597],1260=>[288,548],1273=>[1098,355],1589=>[1089,1106],2458=>[1272,686],2493=>[1797,661],2522=>[1120,1049],2794=>[768,1056],3405=>[1760,158],4181=>[1798,555],17595=>[862,455],26844=>[799,1048],43676=>[1800,642],43689=>[884,878],61760=>[1714,373],64918=>[1020,1046],70030=>[982,517],70048=>[1795,523],73082=>[588,1025],73974=>[1801,207],118475=>[1780,194]];
define('PRICE_TG_ORIGINALS',$originals);
$xmlRows=[];
foreach(json_decode(file_get_contents(__DIR__.'/monitor-price-hotel-xml-evidence.json'),true,32,JSON_THROW_ON_ERROR)['rows'] as $x)$xmlRows[$x['tvid']]=$x;
define('HOOK_HOTEL_XML_B64',base64_encode(json_encode($xmlRows,JSON_THROW_ON_ERROR)));
foreach($originals as $tv=>[$copy,$original]){
    $native='https://t.me/any_toour/'.$original;$target='https://t.me/anytour/'.$copy;
    $posts=['telegram'=>$native,'max'=>'https://max.ru/channel_anytour/fixture'];
    $row=['tourvisor_hotel_id'=>$tv,'posts'=>$posts,'feed_binding'=>[
        'tourvisor_hotel_id'=>$tv,'posts'=>$posts,'destinations'=>$posts,'offer_ids'=>['telegram'=>'tg_'.$tv,'max'=>'max_'.$tv]]];
    $feeds=[];
    foreach(['telegram','max'] as $channel)foreach(['local','public'] as $side){
        $value=$channel==='telegram'&&$side==='local'?$target:$posts[$channel];
        $id=$row['feed_binding']['offer_ids'][$channel];
        $feeds[$side]['hotel-posts-'.$channel.'.xml'][$id]=$feeds[$side]['hotel-posts-all.xml'][$id]=$value;
    }
    $unused=static fn()=>throw new LogicException('copy lookup');
    $accepted=hook_route_row($row,$feeds,$unused);
    hook_need($accepted['posts']===$posts && $accepted['feed_binding']['destinations']['telegram']===$target,'wrong original');
    foreach(['public','local'] as $side)foreach(['telegram','all'] as $kind){
        $bad=$feeds;
        $bad[$side]['hotel-posts-'.$kind.'.xml']['tg_'.$tv]=$side==='public'?$target:$native;
        try{hook_route_row($row,$bad,$unused);throw new LogicException('crossed destination');}
        catch(HookRouteMismatch $expected){}
        catch(RuntimeException $e){hook_need($tv===2458&&$side==='local'&&$kind==='telegram'
            && $e->getMessage()==='hook_route_binding_invalid_stop','unexpected rejection');}
    }
}
echo "26 original destinations confirmed, 104 cross-route mismatches refused\n";
