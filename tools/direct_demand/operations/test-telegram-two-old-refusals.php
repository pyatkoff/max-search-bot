<?php declare(strict_types=1);
// No APP/DB/network. The original evidence file schema is reproduced locally.
umask(0077);
$dir=sys_get_temp_dir().'/price-two-refusals-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
foreach(['telegram-delivery.php', 'telegram-delivery-journal.php', 'telegram-delivery-store.php', 'telegram-delivery-routes.php', 'telegram-price-preview.php', 'telegram-price-history.php', 'telegram-copy.php', 'telegram-anytour.php', 'telegram-fastfill.php', 'telegram-roster.php', 'monitor-price-contract.php', 'monitor-price-journal-delta-tail.php', 'monitor-price-journal-delta-codec.php', 'telegram-218.json', 'telegram-538.json'] as $f)copy(__DIR__.'/'.$f,$dir.'/'.$f);
$store=$dir.'/telegram-delivery-store.php';
$raw=file_get_contents($store);
$raw=str_replace('/var/www/anytoour/data/channel-post-operations',$dir,$raw,$count);
if($count!==1)throw new RuntimeException('fixture root');
file_put_contents($store,$raw);
function hook_read(string $path,int $limit):string{
    $bytes=file_get_contents($path,false,null,0,$limit);
    if(!is_string($bytes))throw new RuntimeException('fixture read');
    return $bytes;
}
require $dir.'/telegram-delivery.php';
$checks=0;
function checkOld(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);++$GLOBALS['checks'];}
$method=new ReflectionMethod(TelegramDelivery::class,'rejectedPlan');
$origin='4dbed91ed747be304f6a6cfd322023e4729f7a9aa76a1b1cfb220e7a0d700fb9';
$new=hash('sha256','new generation receipt');
$negative=['http'=>400,'transport_error'=>false,'data'=>['error_code'=>400,'ok'=>false,'description'=>'Bad Request: MESSAGE_ID_INVALID']];
$targets=[3405=>[1760,74,14216,'20d523151948f14baa0b54ee9c8fb471d22f1ec981a583a9e7830785678f41da'],
    118475=>[1780,447,14215,'57faeb16af51e94f9fc740beee0f95073394dbc4bf190a6d918c69841af93729']];
function evidenceOld(array $intent,array $plan,array $reply):array{
    $key=hash('sha256',json_encode($intent,JSON_THROW_ON_ERROR));$path=$GLOBALS['dir'].'/price-telegram-'.$key.'.json';
    if(file_exists($path))unlink($path);
    [$intent['evidence']]=TelegramDeliveryStore::evidence($intent,[$plan,$reply]);return $intent;
}
function deniedOld(ReflectionMethod $m,int $tv,array $s,array $i,string $receipt,string $label):void{
    try{$result=$m->invoke(null,$tv,$s,$i,$receipt);}catch(Throwable){checkOld(true,$label);return;}
    checkOld($result===null,$label);
}
foreach($targets as $tv=>[$mid,$pub,$ver,$record]){
    $s=TelegramCopyRoster::all()[$tv];
    checkOld(TelegramDeliveryStore::originalEditor($s),'exact known editor '.$tv);
    $plan=['tv'=>$tv,'mid'=>$mid,'publication_id'=>$pub,'version_id'=>$ver,'record_id'=>$record,
        'observed_at'=>'2026-12-26T14:00:00Z'];
    $plan['hash']=tg279Hash($plan);
    $intent=['tv'=>$tv,'url'=>$s['url'],'publication_id'=>$pub,'plan'=>$plan['hash'],'at'=>1798300359578,'receipt'=>$origin];
    $proven=evidenceOld($intent,$plan,$negative);
    $actual=$method->invoke(null,$tv,$s,$proven,$new);
    checkOld(is_array($actual)&&$actual['record_id']===$record,'exact refusal '.$tv);
    deniedOld($method,$tv,$s,$proven,$origin,'same receipt');
    deniedOld($method,$tv,$s,array_replace($proven,['registered'=>1]),$new,'successful register');
    deniedOld($method,$tv,$s,array_replace($proven,['url'=>'https://t.me/anytour/1']),$new,'wrong post');
    deniedOld($method,$tv,$s,array_replace($proven,['receipt'=>hash('sha256','wrong')]),$new,'wrong receipt');
    $bad=$plan;unset($bad['hash']);$bad['version_id']++;$bad['hash']=tg279Hash($bad);
    deniedOld($method,$tv,$s,evidenceOld(array_replace($intent,['plan'=>$bad['hash']]),$bad,$negative),$new,'different old version');
    $bad=$plan;unset($bad['hash']);$bad['record_id']=hash('sha256','wrong');$bad['hash']=tg279Hash($bad);
    deniedOld($method,$tv,$s,evidenceOld(array_replace($intent,['plan'=>$bad['hash']]),$bad,$negative),$new,'different old record');
    $bad=$negative;$bad['data']['description']='Other';
    deniedOld($method,$tv,$s,evidenceOld($intent,$plan,$bad),$new,'different error');
}
checkOld(!TelegramDeliveryStore::originalEditor(TelegramCopyRoster::all()[2626]??['tv'=>2626]),'unrelated editor');
echo "PRICE_TWO_OLD_REFUSALS ".$checks." checks, no network/DB\n";
