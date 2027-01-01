<?php
declare(strict_types=1);
// No external reads or writes. Only the durable receipt store is substituted.
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/telegram-fastfill.php';
final class TelegramDeliveryStore{
    public static array $proof;
    public static function evidence(array $intent):array{return self::$proof;}
    public static function lostReply(array $response):bool{return $response===['http'=>0,'transport_error'=>true];}
}
$source=file_get_contents(__DIR__.'/telegram-delivery.php');
eval(substr($source,strpos($source,'final class TelegramDelivery')));
$pick=new ReflectionMethod(TelegramDelivery::class,'transportPlans');
$check=new ReflectionMethod(TelegramDelivery::class,'transportTarget');
$s=['tv'=>42,'cid'=>6,'mid'=>91,'url'=>'https://t.me/anytour/91'];
$cur=['base'=>'Intro','caption'=>"Intro\n\nold",'button'=>['url'=>'example'],'media'=>'photo','photo'=>'image',
    'version_id'=>15,'publication_id'=>11,'source_hash'=>'old','binding_sha256'=>'bind'];
$plan=['tv'=>42,'mid'=>91,'caption'=>"Intro\n\nlost",'reply_markup'=>['inline_keyboard'=>[[$cur['button']]]],
    'caption_entities'=>[],'record_id'=>'lost']+array_diff_key($cur,array_flip(['button','caption','base']));
$plan['hash']=tg279Hash($plan);
$prior=['state'=>'verified','terms_sha256'=>hash('sha256','old')];
$intent=['tv'=>42,'url'=>$s['url'],'publication_id'=>11,'at'=>100000,'checked'=>300,'receipt'=>'a',
    'evidence'=>'seal','terms_sha256'=>hash('sha256','lost'),'plan'=>$plan['hash']];
$ads=['pending'=>[42=>$intent],'confirmed'=>[42=>$prior]];
TelegramDeliveryStore::$proof=['seal',[$plan,['http'=>0,'transport_error'=>true]]];
$eligible=static fn(array $ad,int $now=400)=>$pick->invoke(null,[42=>$s],['telegram_ads'=>$ad],'b',$now);
$lost=$eligible($ads)[42];
$new=['record_id'=>'next','caption'=>"Intro\n\ncurrent"]+$plan;
$check->invoke(null,$lost,$new,$prior,$cur,null);
foreach([['registered'=>1],['receipt'=>'b'],['at'=>100001],['plan'=>'changed'],['url'=>'wrong'],['evidence'=>'other'],['withdrawal'=>'yes']]as $bad){
    $a=$ads;$a['pending'][42]=$bad+$intent;
    if($eligible($a))throw new LogicException('unsafe pending');
}
foreach([['version_id'=>16],['media'=>'changed'],['binding_sha256'=>'changed'],['button'=>[]],
    ['caption'=>$plan['caption']],['caption'=>$new['caption']],['caption'=>'edited'],[]]as $bad){
    try{$check->invoke(null,$lost,$new,$prior,$bad+$cur,$bad?null:['next_record'=>'next']);}
    catch(RuntimeException){continue;}
    throw new LogicException('unexpected recovery');
}
TelegramDeliveryStore::$proof[1][1]=['http'=>429];
if($eligible($ads))throw new LogicException('rate limit');
echo "Transport resumption: 17 checks, no writes\n";
