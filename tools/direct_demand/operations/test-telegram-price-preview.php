<?php
declare(strict_types=1);

require_once __DIR__.'/telegram-price-preview.php';
require_once __DIR__.'/test-telegram-fastfill.php';
require_once __DIR__.'/test-telegram-anytour.php';

$roster=TelegramPriceRoster::all();
$seen=[];
$now=strtotime('2026-12-23T12:31:00Z');
$generated=gmdate('Y-m-d\TH:i:s\Z',$now);
$revision=hash('sha256','synthetic');
$rejected=0;
$reject=static function(Closure $attempt)use(&$rejected):void{
    try{$attempt();}catch(RuntimeException $e){++$rejected;return;}
    throw new LogicException('candidate falsely accepted');
};
tg279TestOk(count($roster)===538);
$reject(fn()=>TelegramPriceRoster::decode(file_get_contents(__DIR__.'/telegram-538.json')."\n"));
$reject(fn()=>TelegramPricePreview::baseline([]));
foreach(TelegramPriceRoster::CONFLICTS as $tv) {
    tg279TestOk(!isset($roster[$tv]));
    $reject(fn()=>TelegramPricePreview::plan($tv,[],[],[],[],$revision,[$tv=>''],[],[],[]));
}
foreach($roster as $tv=>$s){
    tg279TestOk($s['tv']===$tv && !isset($seen[$s['url']]));
    $seen[$s['url']]=true;
    if($s['cid']===6) tg279TestOk(tg259Spec($s)===$s);
    if(isset(TG279_CURRENT_TEXT[$tv]))tg279TestOk(TG279_CURRENT_TEXT[$tv]===$s['text']);
    $o=tg279TestOffer($tv,$now,98000.0);
    $item=['tourvisorHotelId'=>$tv,'state'=>'observed','offers'=>[$o]];
    $p=tg279Price($tv,$o,$generated,$now);
    $tg=['url'=>$s['url'],'id'=>'tg_'.$tv,'revision'=>$revision,'block'=>$p['block'],'price'=>$o['price']];
    $check=static fn($i,$x,$y)=>TelegramPricePreview::checkFeeds($s,$i,$x,$y,$revision,$generated,$now);
    tg279TestOk($check($item,$tg,$tg)===$o);
    $empty=['block'=>'','price'=>null]+$tg;
    $missing=['tourvisorHotelId'=>$tv,'state'=>'no_fresh_observation','offers'=>[]];
    tg279TestOk($check($missing,$empty,$empty)===null);
    $reject(fn()=>$check($missing,$tg,$tg));
    $reject(fn()=>$check($item,$tg,$empty));
    $reject(fn()=>$check(['offers'=>[$o,$o]]+$item,$tg,$tg));
    foreach(['url'=>'https://t.me/other/1','id'=>'tg_0','price'=>10,'revision'=>'changed','block'=>'stale'] as $k=>$v){
        $other=[$k=>$v]+$tg;
        $reject(fn()=>$check($item,$other,$other));
    }
    foreach([[[$tv=>null],[],[]],[[],[$tv=>'hold'],[]],[[],[],[$tv=>null]]] as [$pending,$held,$prior]){
        $reject(fn()=>TelegramPricePreview::plan($tv,[],$item,$tg,$tg,$revision,[$tv=>''],$pending,$held,$prior));
    }
}
echo json_encode(['validated'=>count($seen),'rejected'=>$rejected],JSON_THROW_ON_ERROR),PHP_EOL;
