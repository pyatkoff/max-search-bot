<?php declare(strict_types=1);
// No APP/DB/network. The production SHA pair is replaced only in the fixture copy.
umask(0077);
$dir=sys_get_temp_dir().'/price-native-receipt-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
foreach(['telegram-anytour.php', 'telegram-roster.php', 'telegram-fastfill.php'] as $f)copy(__DIR__.'/'.$f,$dir.'/'.$f);
$meta=['source_sequence_scope'=>'telegram_update_id','source_sequence'=>'123',
    'source_event_id'=>hash('sha256','event'),'capability'=>'supported','source_revision_ms'=>'1798412568000'];
$snapshot=json_encode(['metadata'=>$meta,'raw_body'=>['edit_date'=>1798412568]],JSON_THROW_ON_ERROR);
$receipt=json_encode(['verified'=>true,'write_attempts'=>0,'content_preserved'=>true,'button_verified'=>true],JSON_THROW_ON_ERROR);
$path=$dir.'/telegram-anytour.php';$src=file_get_contents($path);
$src=str_replace(['94094b95667424d7a6ff2d02e7e270cba83d47a2d2c87671513e60eba3af6adf','dcf4c3c8adad448cedcdedd1f0c5605d4e8cb0efcf287018089d2fb61fc7ecce'],
    [hash('sha256',$snapshot),hash('sha256',$receipt)],$src);
file_put_contents($path,$src);
require $path;
$checks=0;
function eventCheck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);++$GLOBALS['checks'];}
$r=['publication_id'=>4395,'version_id'=>46104,'post_channel_id'=>6,'external_message_id'=>'1746','channel_id'=>'-1001845835645','snapshot_json'=>$snapshot,'receipt_json'=>$receipt];
eventCheck(tg259NativeEvent($r,$meta),'exact observed receipt');
$prior=['observed_event'=>$meta['source_event_id'],'observed_snapshot'=>tg259Hash([$snapshot,$receipt])];
eventCheck(tg259ObservedPrior($r,$meta,$prior),'same exact observation remains usable');
foreach(['publication_id'=>4396,'version_id'=>46105,'post_channel_id'=>10,'external_message_id'=>'1747','channel_id'=>'-1002262666616',
    'snapshot_json'=>$snapshot.' ','receipt_json'=>$receipt.' '] as $key=>$v)
    eventCheck(!tg259NativeEvent(array_replace($r,[$key=>$v]),$meta),'wrong '.$key);
foreach(['source_sequence_scope'=>'other','source_sequence'=>'x','source_event_id'=>'bad','capability'=>'bad','source_revision_ms'=>'1','observation_kind'=>'public_read'] as $key=>$v)
    eventCheck(!tg259NativeEvent($r,array_replace($meta,[$key=>$v])),'wrong '.$key);
eventCheck(!tg259NativeEvent($r,array_replace($meta,['source_event_id'=>hash('sha256','other event')])),'different valid event');
eventCheck(!tg259ObservedPrior($r,$meta,array_replace($prior,['observed_snapshot'=>hash('sha256','other')])),'unrelated prior');
$normal=array_replace($r,['publication_id'=>999,'version_id'=>777,'receipt_json'=>json_encode(['event_id'=>$meta['source_event_id'],'verified'=>true],JSON_THROW_ON_ERROR)]);
eventCheck(tg259NativeEvent($normal,$meta),'ordinary native event remains valid');
eventCheck(!tg259NativeEvent(array_replace($normal,['receipt_json'=>$receipt]),$meta),'other version cannot use special receipt');
eventCheck(!tg259NativeEvent(array_replace($normal,['receipt_json'=>json_encode(['event_id'=>$meta['source_event_id'],'verified'=>true,'reconciled'=>true])]),$meta),'ordinary reconciled event refused');
echo "PRICE_REGISTERED_NATIVE_RECEIPT ".$checks." checks, no network/DB\n";
