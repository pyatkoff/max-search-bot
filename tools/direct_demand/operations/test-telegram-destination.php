<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-destination.php';
require_once __DIR__.'/telegram-copy.php';

function checkDestination(bool $ok):void
{
    if(!$ok)throw new LogicException('destination regression');
}
$rows=json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),true,64,JSON_THROW_ON_ERROR)['rows'];
$extra=json_decode(file_get_contents(__DIR__.'/monitor-price-feed55-approved-20261208.json'),true,64,JSON_THROW_ON_ERROR)['rows'];
$all=json_decode(file_get_contents(__DIR__.'/telegram-1589-routes.json'),true,4,JSON_THROW_ON_ERROR);
checkDestination(count($all)===1589);
$copies=TelegramCopyRoster::all();
$destinations=$counts=[];
$native=array_column(array_merge($rows,$extra),null,'tourvisor_hotel_id');
checkDestination(count($native)===1043 && !array_intersect_key($native,TelegramPriceRoster::all()));
foreach($all as $tv=>$url){
    $post=$native[$tv]['posts']['telegram']??'';
    $scope=telegramDestination($tv,$post,$url,$url);
    $copy=$copies[$tv]??null;
    checkDestination(($copy!==null)===in_array($scope,['transferred','legacy','xml_only'],true));
    if($copy!==null) {
        checkDestination($post!==$url && $copy['url']===$url);
        if($scope==='transferred'){
            checkDestination(in_array($copy['group'],['moved','unavailable'],true)
                && monitor_hook_transferred_telegram_target($tv)===[$post,$url,$copy['publication'],$copy['mid']]);
        }elseif($scope==='legacy'){
            checkDestination($tv===2458 ? $copy['group']==='moved' && $copy['publication']===4243
                && $copy['mid']===1272 : $copy['group']==='legacy');
        }else checkDestination($copy['group']==='xml' && $copy['hold']==='xml');
        unset($copies[$tv]);
    }
    $counts[$scope]=1+($counts[$scope]??0);
    checkDestination(telegramReceiptMatchesDestination($scope,$url,$post)===($scope==='original'));
    checkDestination(!telegramReceiptMatchesDestination($scope,$url,$post.'9'));
    if($scope!=='wrong_id'){
        checkDestination(!isset($destinations[$url]));
        $destinations[$url]=true;
    }
    try{telegramDestination($tv,$post,$url,$url.'0');throw new LogicException('different feeds');}
    catch(RuntimeException $e){checkDestination($e->getMessage()==='telegram_xml_disagree');}
}
checkDestination(!$copies);
ksort($counts);
checkDestination($counts===['legacy'=>7,'original'=>825,'preview'=>538,'transferred'=>204,'wrong_id'=>8,'xml_only'=>7]);
$byId=[];
foreach($all as $tv=>$url)$byId['tg_'.$tv]=$url;
ksort($byId,SORT_STRING);
$bytes='';
foreach($byId as $key=>$url)$bytes.=$key."\t".$url."\n";
checkDestination(hash('sha256',$bytes)==='4885049294f053f92e7d29f9f0934d043a5bee65656bdc8dc0b3ba602bd2c473');
echo json_encode($counts,JSON_THROW_ON_ERROR),PHP_EOL;
