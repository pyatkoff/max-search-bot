<?php
declare(strict_types=1);
// Cold process. No route preflight, no provider, no real APP or secrets.
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
foreach(['hook_load_telegram_reader','hook_attempt_photo','hook_attempt_post_readback'] as $name){
    $start=strpos($driver,'function '.$name.'(');
    if($start===false)throw new LogicException($name);
    eval(substr($driver,$start,strpos($driver,"\n}",$start)-$start+2));
}
function hook_need(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function hook_git(array $args,string $error):string{
    global $pin,$checks;
    ++$checks;
    hook_need($args===['hash-object','--',getcwd().'/services/PromotedHotelPriceWriter.php'],'wrong_path');
    return $pin;
}
class ChannelPostButtonTransport{static function buttonUrl($post){return 'button';}}
class ChannelPostRegistryService{function publication($id){global $p;return $p;}}
function hook_attempt_telegram_caption($html,$channel,$mid,$button){return $html;}
$registry=new ChannelPostRegistryService();
$url='https://t.me/any_toour/131';
$p=['project_key'=>'anytour','platform'=>'telegram','state'=>'sent','external_message_id'=>'131',
    'snapshot'=>['post_url'=>$url,'text'=>'target','metadata'=>['monitor_price_record_id'=>'record'],
    'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>'photo']]]];
$plan=['publication_id'=>1,'mid'=>'131','url'=>$url,'photo'=>['telegram','photo'],'button'=>'button',
    'old'=>hash('sha256','old'),'target'=>hash('sha256','target')];
$read=fn($id)=>hook_attempt_post_readback($registry,'telegram',$plan,$id);
$cwd=getcwd();$dir=sys_get_temp_dir().'/price-reader-'.bin2hex(random_bytes(8));
mkdir($dir.'/services',0700,true);chdir($dir);
$file=$dir.'/services/PromotedHotelPriceWriter.php';
file_put_contents($file,'<?php class PromotedHotelPriceWriter {static function publicBytes($url){return "target";}}');
try{
    $checks=0;$pin=str_repeat('0',40);
    try{$read('record');throw new LogicException('bad_pin_accepted');}
    catch(RuntimeException $e){hook_need($e->getMessage()==='hook_runtime_changed_stop','unexpected_stop');}
    hook_need(!class_exists('PromotedHotelPriceWriter',false),'unverified_load');
    $pin='3f0eab4a96af1396bf45b4df6174c9514f9d4537';
    hook_need($read('record')==='target' && $read('different')==='other' && $checks===2,'wrong_readback');
    echo "Cold Telegram readback verified\n";
}finally{chdir($cwd);unlink($file);rmdir($dir.'/services');rmdir($dir);}
